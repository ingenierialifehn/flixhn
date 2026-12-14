import React, { useRef, useState, useEffect, useMemo, useCallback } from 'react';
import api from '../../services/api';
import {
  Search,
  DownloadCloud,
  Film,
  Tv,
  Check,
  RefreshCw,
  ExternalLink,
  X,
  Filter,
  Sparkles,
  Folder,
  Layers,
  CheckCircle2,
  AlertCircle,
  Clock,
  Eye,
  EyeOff,
  Play,
  Zap,
  Copy,
  KeyRound,
  User,
  Link2,
  Save,
} from 'lucide-react';
import FolderPickerModal from './FolderPickerModal';
import OttPlayerModal from './OttPlayerModal';
import { notifyCatalogUpdated } from '../../utils/catalogEvents';

// Función para generar resultados dinámicos realistas según la consulta del usuario
export const generateSimulatedResults = (query = '', provider = 'all') => {
  return [];
};

/**
 * Insignia vectorial o estilizada de la plataforma para las tarjetas de catálogo remoto.
 */
export const PlatformMiniBadge = ({ provider }) => {
  const norm = String(provider || '').toLowerCase().trim();
  switch (norm) {
    case 'netflix':
      return (
        <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded text-[10px] font-black uppercase tracking-wider bg-black/80 text-[#E50914] border border-red-500/40 shadow-sm backdrop-blur-md">
          <span className="w-1.5 h-1.5 rounded-full bg-[#E50914]" />
          Netflix
        </span>
      );
    case 'disney':
    case 'disneyplus':
    case 'disney_plus':
      return (
        <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded text-[10px] font-black uppercase tracking-wider bg-[#0c1b33]/90 text-blue-400 border border-blue-500/40 shadow-sm backdrop-blur-md">
          <span className="w-1.5 h-1.5 rounded-full bg-blue-400" />
          Disney+
        </span>
      );
    case 'hbo_max':
    case 'max':
    case 'hbo':
      return (
        <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded text-[10px] font-black uppercase tracking-wider bg-[#5822b4]/30 text-purple-300 border border-purple-500/40 shadow-sm backdrop-blur-md">
          <span className="w-1.5 h-1.5 rounded-full bg-purple-400" />
          Max (HBO)
        </span>
      );
    case 'amazon_prime':
    case 'prime_video':
    case 'prime':
    case 'amazon':
      return (
        <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded text-[10px] font-black uppercase tracking-wider bg-sky-950/80 text-[#00A8E1] border border-sky-500/40 shadow-sm backdrop-blur-md">
          <span className="w-1.5 h-1.5 rounded-full bg-[#00A8E1]" />
          Prime Video
        </span>
      );
    case 'apple_tv':
    case 'apple_tv_plus':
    case 'apple':
      return (
        <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded text-[10px] font-black uppercase tracking-wider bg-zinc-900/90 text-zinc-200 border border-zinc-700/60 shadow-sm backdrop-blur-md">
          <span className="w-1.5 h-1.5 rounded-full bg-zinc-300" />
          Apple TV+
        </span>
      );
    case 'paramount':
    case 'paramount_plus':
      return (
        <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded text-[10px] font-black uppercase tracking-wider bg-blue-950/80 text-blue-400 border border-blue-600/40 shadow-sm backdrop-blur-md">
          <span className="w-1.5 h-1.5 rounded-full bg-blue-500" />
          Paramount+
        </span>
      );
    case 'crunchyroll':
      return (
        <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded text-[10px] font-black uppercase tracking-wider bg-orange-950/80 text-orange-400 border border-orange-500/40 shadow-sm backdrop-blur-md">
          <span className="w-1.5 h-1.5 rounded-full bg-orange-400" />
          Crunchyroll
        </span>
      );
    default:
      return (
        <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded text-[10px] font-black uppercase tracking-wider bg-zinc-900 text-zinc-300 border border-zinc-700/50 shadow-sm backdrop-blur-md">
          <span className="w-1.5 h-1.5 rounded-full bg-zinc-400" />
          {provider || 'OTT'}
        </span>
      );
  }
};

// Base local de respaldo vacía: Se nutre 100% del catálogo real conectado desde la API
const CURATED_OTT_CATALOG = [];

const SUGGESTION_CHIPS = [
  'The Witcher',
  'Stranger Things',
  'Loki',
  'The Last of Us',
  'Avatar',
  'The Boys',
  'One Piece',
  'Fallout',
  'Arcane',
  'House of the Dragon',
];

/**
 * Explorador y Buscador de Catálogo Remoto On-Demand (FlixGrab Engine)
 */
export default function OttRemoteCatalogExplorer({
  onTaskCreated,
  showToast,
  onNavigateToDownloads = null,
  connectedProviders = [],
  targetProviderFromParent = null,
  activeDownloadingTasks = [],
  allTasks = [],
}) {
  const [searchQuery, setSearchQuery] = useState('');
  const [selectedProvider, setSelectedProvider] = useState('all');
  const [mediaTypeFilter, setMediaTypeFilter] = useState('all'); // 'all' | 'movie' | 'series'
  const [results, setResults] = useState([]);
  const [loading, setLoading] = useState(false);
  const [searchedOnce, setSearchedOnce] = useState(false);
  const [searchNotice, setSearchNotice] = useState(null);

  // Sincronizar selección de plataforma desde el padre si cambia
  useEffect(() => {
    if (targetProviderFromParent) {
      setSelectedProvider(targetProviderFromParent);
    }
  }, [targetProviderFromParent]);

  // Lista sincronizada de proveedores conectados
  const [providersList, setProvidersList] = useState(connectedProviders || []);

  useEffect(() => {
    if (connectedProviders && connectedProviders.length > 0) {
      setProvidersList(connectedProviders);
    } else {
      api
        .get('/admin/ott-providers')
        .then((res) => {
          if (res.data?.providers && Array.isArray(res.data.providers)) {
            setProvidersList(res.data.providers);
          }
        })
        .catch(() => {});
    }
  }, [connectedProviders]);

  const activeConnectedProviders = useMemo(() => {
    return (providersList || []).filter((p) => p.status === 'connected');
  }, [providersList]);

  // Resolver qué proveedor conectado debe asumir la descarga
  const resolveTargetProvider = useCallback(
    (item) => {
      if (item?.provider) {
        return item.provider;
      }
      if (item?.platform) {
        return item.platform;
      }
      if (selectedProvider && selectedProvider !== 'all') {
        return selectedProvider;
      }
      if (activeConnectedProviders.length > 0) {
        const match = activeConnectedProviders.find(
          (p) => p.provider === item?.provider
        );
        if (match) return match.provider;
        return activeConnectedProviders[0].provider;
      }
      return 'netflix';
    },
    [activeConnectedProviders, selectedProvider]
  );

  // Modal de confirmación de descarga
  const [confirmItem, setConfirmItem] = useState(null);
  const [downloadQuality, setDownloadQuality] = useState('1080p');
  const [targetFolder, setTargetFolder] = useState('/storage/media');
  const [submittingDownload, setSubmittingDownload] = useState(false);
  const [submittingTitles, setSubmittingTitles] = useState({});
  const [folderPickerOpen, setFolderPickerOpen] = useState(false);

  // Estado del reproductor modal embebido On-Net
  const [activePlayerMedia, setActivePlayerMedia] = useState(null);

  // Estado del modal pequeño de enlace directo y credenciales visuales de plataforma OTT
  const [accessModalItem, setAccessModalItem] = useState(null);
  const [accessModalData, setAccessModalData] = useState(null);
  const [accessModalLoading, setAccessModalLoading] = useState(false);
  const [accessModalError, setAccessModalError] = useState(null);
  const [showAccessPassword, setShowAccessPassword] = useState(true);
  const [copiedField, setCopiedField] = useState(null);
  const [savingAccessJson, setSavingAccessJson] = useState(false);
  const [accessJsonSavedPath, setAccessJsonSavedPath] = useState(null);

  const handleCloseAccessModal = useCallback(() => {
    setAccessModalItem(null);
    setAccessModalData(null);
    setAccessModalLoading(false);
    setAccessModalError(null);
    setCopiedField(null);
    setSavingAccessJson(false);
    setAccessJsonSavedPath(null);
  }, []);

  useEffect(() => {
    if (!accessModalItem) return;
    const onKeyDown = (e) => {
      if (e.key === 'Escape') handleCloseAccessModal();
    };
    window.addEventListener('keydown', onKeyDown);
    return () => window.removeEventListener('keydown', onKeyDown);
  }, [accessModalItem, handleCloseAccessModal]);

  const handleCopyAccessField = useCallback((field, value) => {
    if (!value) return;
    const copySuccess = () => {
      setCopiedField(field);
      setTimeout(() => {
        setCopiedField((prev) => (prev === field ? null : prev));
      }, 1800);
    };

    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(value).then(copySuccess).catch(() => {
        try {
          const ta = document.createElement('textarea');
          ta.value = value;
          ta.style.position = 'fixed';
          ta.style.opacity = '0';
          document.body.appendChild(ta);
          ta.select();
          document.execCommand('copy');
          document.body.removeChild(ta);
          copySuccess();
        } catch {}
      });
    } else {
      try {
        const ta = document.createElement('textarea');
        ta.value = value;
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        document.execCommand('copy');
        document.body.removeChild(ta);
        copySuccess();
      } catch {}
    }
  }, []);

  const handleOpenAccessModal = useCallback(async (item) => {
    if (!item || !item.title) return;
    const assignedProvider = resolveTargetProvider(item);
    setAccessModalItem({ ...item, assignedProvider });
    setAccessModalData(null);
    setAccessModalError(null);
    setAccessModalLoading(true);
    setShowAccessPassword(true);
    setCopiedField(null);
    setSavingAccessJson(false);
    setAccessJsonSavedPath(null);

    try {
      const res = await api.post('/admin/ott-providers/extract-access', {
        title_id: Number.isInteger(Number(item.title_id)) && Number(item.title_id) > 0 ? Number(item.title_id) : null,
        title: item.title,
        original_title: item.original_title || item.title,
        provider: assignedProvider,
        platform: item.platform || assignedProvider,
        media_type: item.media_type || item.type || 'movie',
        web_url: item.web_url || null,
        app_url: item.app_url || null,
        poster_url: item.poster_url || item.poster || null,
        backdrop_url: item.backdrop_url || item.poster_url || item.poster || null,
        overview: item.overview || item.description || null,
        year: item.year || item.release_year || null,
        genre: item.genre || null,
        ensure_title: true,
      });

      if (res?.data?.success) {
        setAccessModalData(res.data);
      } else {
        setAccessModalError(res?.data?.message || 'No se pudo extraer la información de acceso.');
      }
    } catch (err) {
      const msg = err?.response?.data?.message || 'No se pudo consultar el enlace y las credenciales de la plataforma.';
      setAccessModalError(msg);
      if (item.web_url) {
        setAccessModalData({
          url: item.web_url,
          app_url: item.app_url || item.web_url,
          provider: assignedProvider,
          platform_name: assignedProvider,
          platform_color: '#E50914',
          is_direct_url: true,
          account: null,
        });
      }
    } finally {
      setAccessModalLoading(false);
    }
  }, [resolveTargetProvider]);

  const handleSaveAccessJson = useCallback(async () => {
    if (!accessModalItem || savingAccessJson) return;
    const targetUrl = accessModalData?.url || accessModalItem.web_url || '';
    if (!targetUrl) {
      setAccessModalError('No hay una URL disponible para guardar en datos.json.');
      return;
    }

    setSavingAccessJson(true);
    setAccessModalError(null);
    setAccessJsonSavedPath(null);

    try {
      const assignedProvider =
        accessModalData?.provider || accessModalItem.assignedProvider || accessModalItem.provider || 'netflix';
      const platformName =
        accessModalData?.platform_name || assignedProvider;

      const res = await api.post('/admin/ott-providers/save-access-json', {
        url: targetUrl,
        username: accessModalData?.account?.username || '',
        email: accessModalData?.account?.username || '',
        password: accessModalData?.account?.password || '',
        provider: assignedProvider,
        platform: platformName,
        platform_name: platformName,
        title: accessModalData?.title || accessModalItem.title || '',
        media_type: accessModalData?.media_type || accessModalItem.media_type || accessModalItem.type || 'movie',
      });

      if (res?.data?.success) {
        const savedPath = res.data.path || '/home/server01/MediaImporter/datos.json';
        setAccessJsonSavedPath(savedPath);
        if (showToast) {
          showToast('success', `Datos guardados en ${savedPath}`, 'datos.json generado');
        }
      } else {
        const msg = res?.data?.message || 'No se pudo guardar datos.json.';
        setAccessModalError(msg);
        if (showToast) {
          showToast('error', msg, 'Error al guardar JSON');
        }
      }
    } catch (err) {
      const msg =
        err?.response?.data?.message ||
        'No se pudo guardar datos.json en /home/server01/MediaImporter.';
      setAccessModalError(msg);
      if (showToast) {
        showToast('error', msg, 'Error al guardar JSON');
      }
    } finally {
      setSavingAccessJson(false);
    }
  }, [accessModalItem, accessModalData, savingAccessJson, showToast]);

  const isGenericOttSearchUrl = useCallback((url) => {
    if (!url || typeof url !== 'string') return true;
    const trimmed = url.trim();
    if (!trimmed.startsWith('http://') && !trimmed.startsWith('https://')) return true;
    return /\/search(?:\?|\/|$)|[?&]q=|[?&]k=/i.test(trimmed);
  }, []);

  // Timers de sondeo por título para verificar /api/download.php mientras yt-dlp descarga en segundo plano
  const workerPollTimersRef = useRef({});

  const stopWorkerPolling = useCallback((key) => {
    if (workerPollTimersRef.current[key]) {
      clearInterval(workerPollTimersRef.current[key]);
      delete workerPollTimersRef.current[key];
    }
  }, []);

  useEffect(() => {
    return () => {
      Object.values(workerPollTimersRef.current).forEach((timerId) => clearInterval(timerId));
      workerPollTimersRef.current = {};
    };
  }, []);

  const sanitizeTitleKey = useCallback((titleStr, uniqueId = null) => {
    const normalizeAscii = (val) =>
      String(val || '')
        .normalize('NFKD')
        .replace(/[\u0300-\u036f]/g, '')
        .trim();

    let clean = normalizeAscii(titleStr)
      .replace(/\s+/g, '_')
      .replace(/[^A-Za-z0-9_-]/g, '')
      .replace(/_+/g, '_')
      .replace(/^_+|_+$/g, '');

    if (!clean) clean = 'video';

    const cleanId = uniqueId
      ? normalizeAscii(uniqueId)
          .replace(/[^A-Za-z0-9_-]/g, '')
          .replace(/^_+|_+$/g, '')
      : '';

    let stem = clean;
    if (cleanId) {
      const suffix = `_${cleanId}`;
      if (clean.toLowerCase().endsWith(suffix.toLowerCase())) {
        stem = clean.slice(0, 50).replace(/_+$/g, '') || cleanId.slice(0, 50);
      } else if (cleanId.length >= 50) {
        stem = cleanId.slice(0, 50);
      } else {
        const budget = 50 - suffix.length;
        const basePart = clean.slice(0, budget).replace(/_+$/g, '');
        stem = basePart ? `${basePart}${suffix}` : cleanId;
      }
    } else {
      stem = clean.slice(0, 50).replace(/_+$/g, '') || 'video';
    }

    return stem.toLowerCase();
  }, []);

  /**
   * Consulta periódicamente GET /api/download.php?filename=... (o ?title=...&id=...) para detectar
   * cuando el .mp4 final ya existe en /var/www/html/storage/media/ y cambiar el estado a "Disponible".
   */
  const startWorkerPolling = useCallback(
    (item, targetFilename = null) => {
      if (!item?.title && !targetFilename) return;
      const itemUniqueId = String(
        item?.unique_id || item?.external_id || item?.tmdb_id || item?.title_id || item?.id || ''
      ).trim();
      const pollKey =
        (targetFilename ? String(targetFilename).toLowerCase() : '') ||
        sanitizeTitleKey(item?.title, itemUniqueId) ||
        String(item?.id || item?.title);
      stopWorkerPolling(pollKey);

      const checkOnce = async () => {
        try {
          const params = targetFilename
            ? { filename: targetFilename }
            : { title: item.title, ...(itemUniqueId ? { id: itemUniqueId } : {}) };
          const res = await api.get('/download', { params });
          const info = res?.data;
          if (!info) return;

          if (info.available || info.status === 'available' || info.exists) {
            stopWorkerPolling(pollKey);
            setResults((prev) =>
              prev.map((r) =>
                r.id === item.id || r.title === item.title
                  ? {
                      ...r,
                      is_already_downloaded: true,
                      is_downloading: false,
                      is_in_queue: false,
                      download_status: 'AVAILABLE',
                      progress: 100,
                      localFilePath: info.path || r.localFilePath,
                      filePath: info.path || r.filePath,
                      file_path: info.path || r.file_path,
                      mediaUrl: info.media_url || r.mediaUrl,
                    }
                  : r
              )
            );
            if (showToast) {
              showToast(
                'success',
                `"${item.title}" completado y disponible en ${info.path || '/var/www/html/storage/media/'}.`,
                'Disponible'
              );
            }
            notifyCatalogUpdated({ action: 'download_completed', title: item.title, path: info.path });
          } else if (info.downloading || info.status === 'downloading') {
            setResults((prev) =>
              prev.map((r) =>
                r.id === item.id || r.title === item.title
                  ? {
                      ...r,
                      is_downloading: true,
                      is_in_queue: false,
                      is_already_downloaded: false,
                      download_status: 'DOWNLOADING',
                      progress: typeof info.progress === 'number' ? info.progress : (r.progress || 0),
                    }
                  : r
              )
            );
          } else if (info.status === 'error') {
            stopWorkerPolling(pollKey);
            setResults((prev) =>
              prev.map((r) =>
                r.id === item.id || r.title === item.title
                  ? {
                      ...r,
                      is_downloading: false,
                      is_in_queue: false,
                      download_status: 'ERROR',
                    }
                  : r
              )
            );
            if (showToast) {
              showToast('error', info.message || `Error descargando "${item.title}".`, 'Error de descarga');
            }
          }
        } catch {
          // Reintentar silenciosamente en el siguiente intervalo
        }
      };

      workerPollTimersRef.current[pollKey] = setInterval(checkOnce, 3000);
    },
    [sanitizeTitleKey, stopWorkerPolling, showToast]
  );

  /**
   * Al hacer clic en "Descargar" en la interfaz FlixGrab:
   * 1. Envía POST /api/download.php con { title, stream_url } (enlace HLS .m3u8 de OTTSync).
   * 2. Muestra "Descargando..." mientras yt-dlp descarga y une el video a .mp4 en segundo plano.
   * 3. Verifica periódicamente si el archivo ya existe en el servidor y cambia el estado a "Disponible".
   */
  const startFlixGrabDownload = useCallback(
    async (item, explicitUrl = null, explicitTitleId = null) => {
      if (!item || !item.title) return;

      const submitKey = String(item.id || item.unique_id || item.title);
      if (submittingTitles[submitKey]) return;

      const assignedProvider = resolveTargetProvider(item);
      const normalizedMediaType =
        (item.media_type || item.type) === 'series' || (item.media_type || item.type) === 'Serie'
          ? 'series'
          : 'movie';

      setSubmittingTitles((prev) => ({ ...prev, [submitKey]: true }));

      try {
        let resolvedUrl = (
          explicitUrl ||
          item.stream_url ||
          item.hls_url ||
          item.m3u8_url ||
          item.download_url ||
          item.web_url ||
          ''
        ).trim();
        let resolvedTitleId =
          Number.isInteger(Number(explicitTitleId)) && Number(explicitTitleId) > 0
            ? Number(explicitTitleId)
            : Number.isInteger(Number(item.title_id)) && Number(item.title_id) > 0
              ? Number(item.title_id)
              : null;

        // 1. Si falta la URL del stream (o es una URL genérica de búsqueda), intentar extraerla vía extract-access
        if (!resolvedUrl || isGenericOttSearchUrl(resolvedUrl)) {
          try {
            const accessRes = await api.post('/admin/ott-providers/extract-access', {
              title_id: resolvedTitleId,
              title: item.title,
              original_title: item.original_title || item.title,
              provider: assignedProvider,
              platform: item.platform || assignedProvider,
              media_type: normalizedMediaType,
              web_url: resolvedUrl || null,
              app_url: item.app_url || null,
              poster_url: item.poster_url || item.poster || null,
              backdrop_url: item.backdrop_url || item.poster_url || item.poster || null,
              overview: item.overview || item.description || '',
              year: item.year || item.release_year || null,
              genre: item.genre || 'Streaming',
              ensure_title: true,
            });

            if (accessRes?.data?.stream_url || accessRes?.data?.url) {
              resolvedUrl = String(accessRes.data.stream_url || accessRes.data.url).trim();
            }
            if (accessRes?.data?.title_id) {
              resolvedTitleId = Number(accessRes.data.title_id);
            }
          } catch {
            // Continuar si ya teníamos una URL o informar abajo si sigue vacía
          }
        }

        if (!resolvedUrl) {
          throw new Error('No se encontró un enlace HLS (stream_url) válido para descargar este título.');
        }

        // 2. Enviar petición POST a api/download.php con title, id único y stream_url
        const uniqueMovieId = String(
          item.unique_id || item.external_id || item.tmdb_id || resolvedTitleId || item.id || ''
        ).trim();

        const downloadRes = await api.post('/download', {
          title: item.title,
          stream_url: resolvedUrl,
          ...(uniqueMovieId ? { id: uniqueMovieId } : {}),
        });

        const data = downloadRes?.data || {};
        if (data.status === 'error') {
          throw new Error(data.message || 'No se pudo iniciar la descarga en el servidor.');
        }

        const isAlreadyAvailable = Boolean(data.available || data.state === 'available');
        const outputPath =
          data.path ||
          `/var/www/html/storage/media/${sanitizeTitleKey(item.title, uniqueMovieId)}.mp4`;

        // 3. Actualizar la tarjeta en la grilla inmediatamente ("Descargando..." o "Disponible")
        setResults((prev) =>
          prev.map((r) =>
            r.id === item.id || r.title === item.title
              ? {
                  ...r,
                  title_id: resolvedTitleId || r.title_id,
                  stream_url: resolvedUrl,
                  web_url: resolvedUrl,
                  localFilePath: outputPath,
                  filePath: outputPath,
                  file_path: outputPath,
                  mediaUrl: data.media_url || r.mediaUrl,
                  download_status: isAlreadyAvailable ? 'AVAILABLE' : 'DOWNLOADING',
                  is_in_queue: false,
                  is_downloading: !isAlreadyAvailable,
                  is_already_downloaded: isAlreadyAvailable,
                  progress: isAlreadyAvailable ? 100 : Number(data.progress ?? 0),
                }
              : r
          )
        );

        // Si está descargando en segundo plano, iniciar sondeo usando el filename exacto generado
        if (!isAlreadyAvailable) {
          startWorkerPolling(item, data.filename || null);
        }

        // Notificar a la cola local si el componente padre está suscrito
        if (onTaskCreated) {
          onTaskCreated({
            id: `worker_${data.safe_title || sanitizeTitleKey(item.title, uniqueMovieId)}`,
            title_id: resolvedTitleId,
            title: item.title,
            provider: assignedProvider,
            media_type: normalizedMediaType,
            poster_url: item.poster_url || item.poster,
            quality: item.quality || '1080p',
            status: isAlreadyAvailable ? 'completed' : 'downloading',
            progress: isAlreadyAvailable ? 100 : Number(data.progress || 0),
            download_speed: isAlreadyAvailable
              ? 'Disponible'
              : `${data.engine === 'ffmpeg' ? 'FFmpeg' : 'yt-dlp'} (HLS → MP4)`,
            file_path: outputPath,
            download_url: resolvedUrl,
          });
        }

        // Cerrar modal de acceso si la descarga se lanzó desde él
        if (accessModalItem && (accessModalItem.id === item.id || accessModalItem.title === item.title)) {
          handleCloseAccessModal();
        }

        // 4. Notificación clara al usuario
        if (showToast) {
          showToast(
            'success',
            isAlreadyAvailable
              ? `"${item.title}" ya está disponible en ${outputPath}.`
              : `"${item.title}" descargándose en segundo plano hacia ${outputPath}.`,
            isAlreadyAvailable ? 'Disponible' : 'Descargando...',
            onNavigateToDownloads
              ? {
                  actionLabel: 'Ver estado de descargas →',
                  onAction: onNavigateToDownloads,
                }
              : null
          );
        }
      } catch (err) {
        const errMsg =
          err?.response?.data?.message ||
          err?.message ||
          `No se pudo iniciar la descarga para "${item.title}".`;
        console.error('[FlixGrab] Error en startFlixGrabDownload:', err);
        if (showToast) {
          showToast('error', errMsg, 'Error al iniciar descarga');
        }
      } finally {
        setSubmittingTitles((prev) => {
          const next = { ...prev };
          delete next[submitKey];
          return next;
        });
      }
    },
    [
      submittingTitles,
      resolveTargetProvider,
      isGenericOttSearchUrl,
      sanitizeTitleKey,
      startWorkerPolling,
      onTaskCreated,
      accessModalItem,
      handleCloseAccessModal,
      showToast,
      onNavigateToDownloads,
    ]
  );

  const handleOpenPlayer = useCallback((item) => {
    if (!item) {
      console.warn('[FlixGrab] handleOpenPlayer invocado con item no definido');
      return;
    }
    const assignedProvider = resolveTargetProvider(item);
    const uniqueId = item.unique_id || item.id || `ott_${Date.now()}`;
    const slug = (item.title || 'media').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
    const dynamicFilePath = item.localFilePath || item.filePath || item.local_file_path || item.file_path || `/var/www/html/storage/media/${assignedProvider}/${uniqueId}/${slug}.mp4`;
    const streamUrl = item.mediaUrl || `/api/media/stream?path=${encodeURIComponent(dynamicFilePath)}&title=${encodeURIComponent(item.title || 'FlixHN')}`;

    console.log('[FlixGrab] Clic en reproducir para:', dynamicFilePath, { item });

    setActivePlayerMedia({
      title: item.title,
      original_title: item.original_title || item.title,
      filePath: dynamicFilePath,
      localFilePath: dynamicFilePath,
      local_file_path: dynamicFilePath,
      file_path: dynamicFilePath,
      streamUrl: streamUrl,
      poster: item.poster || item.poster_url,
      provider: assignedProvider,
      quality: item.quality || item.quality_available || '4K HDR On-Net',
      year: item.year || item.release_year,
      mediaType: item.type || item.media_type,
      playbackMode: 'local',
    });
  }, [resolveTargetProvider]);

  /**
   * Extrae el ID numérico de Netflix desde un resultado de búsqueda interna
   * y pasa la URL normalizada /watch/{ID} al reproductor HLS (OttPlayerModal).
   */
  const extractNetflixNumericId = useCallback((item) => {
    if (!item) return null;
    if (item.netflix_id && /^\d+$/.test(String(item.netflix_id).trim())) {
      return String(item.netflix_id).trim();
    }
    const urlCandidates = [item.watch_url, item.url, item.title_url, item.web_url, item.app_url];
    for (const u of urlCandidates) {
      if (typeof u === 'string') {
        const m = u.match(/(?:netflix\.com\/(?:[^/?#]+\/)?(?:title|watch)\/|[?&]jbv=|netflix:\/\/title\/)(\d+)/i);
        if (m && m[1]) return m[1];
      }
    }
    const idCandidates = [item.id, item.unique_id];
    for (const rawId of idCandidates) {
      if (rawId) {
        const m = String(rawId).match(/(\d{5,})/);
        if (m && m[1]) return m[1];
      }
    }
    return null;
  }, []);

  const handlePlayNormalizedWatch = useCallback(
    async (item) => {
      if (!item) return;

      const netflixId = extractNetflixNumericId(item);
      let normalizedWatchUrl =
        item.watch_url ||
        (netflixId ? `https://www.netflix.com/watch/${netflixId}` : null);

      // Resolver /watch/{ID} normalizado desde el backend (/api/ottsync/play/{netflixId})
      if (netflixId) {
        try {
          const playRes = await api.get(`/ottsync/play/${encodeURIComponent(netflixId)}`);
          if (playRes?.data?.watch_url || playRes?.data?.url) {
            normalizedWatchUrl = String(playRes.data.watch_url || playRes.data.url).trim();
          }
        } catch {
          // Mantener la URL normalizada https://www.netflix.com/watch/{ID}
        }
      }

      if (!normalizedWatchUrl) {
        if (showToast) {
          showToast('error', `No se pudo resolver el ID de Netflix para "${item.title}".`, 'URL /watch no disponible');
        }
        return;
      }

      const assignedProvider = resolveTargetProvider(item);
      console.log('[FlixGrab] Reproduciendo resultado seleccionado en reproductor HLS:', {
        title: item.title,
        netflixId,
        watchUrl: normalizedWatchUrl,
      });

      setActivePlayerMedia({
        title: item.title,
        original_title: item.original_title || item.title,
        netflixId,
        netflix_id: netflixId,
        watchUrl: normalizedWatchUrl,
        watch_url: normalizedWatchUrl,
        streamUrl: normalizedWatchUrl,
        poster: item.poster || item.poster_url,
        provider: assignedProvider,
        quality: item.quality || item.quality_available || 'HLS / Watch',
        year: item.year || item.release_year,
        mediaType: item.type || item.media_type,
        playbackMode: 'hls',
      });
    },
    [extractNetflixNumericId, resolveTargetProvider, showToast]
  );

  const searchRequestIdRef = useRef(0);
  const skipNextDebounceQueryRef = useRef(null);

  // Consulta al endpoint genérico de OTTSync (/api/v1/search)
  const handleSearch = useCallback(
    async (query = '', providerOverride = null) => {
      const cleanQuery = (query || '').trim();
      const activeProvider = providerOverride !== null ? providerOverride : selectedProvider;
      const requestId = ++searchRequestIdRef.current;
      setSearchNotice(null);

      if (!cleanQuery) {
        setResults([]);
        setLoading(false);
        return;
      }

      setLoading(true);

      try {
        const params = { q: cleanQuery };
        if (activeProvider && activeProvider !== 'all') {
          params.platform = activeProvider;
        }

        const res = await api.get('/v1/search', { params });
        if (requestId !== searchRequestIdRef.current) {
          return;
        }

        if (res?.data?.message) {
          setSearchNotice(res.data.message);
        }

        let rawItems = [];
        if (Array.isArray(res?.data)) {
          rawItems = res.data;
        } else if (Array.isArray(res?.data?.results)) {
          rawItems = res.data.results;
        } else if (Array.isArray(res?.data?.data)) {
          rawItems = res.data.data;
        } else if (Array.isArray(res?.data?.titles)) {
          rawItems = res.data.titles;
        }

        const data = rawItems.map((entry) => {
          const rawType = String(entry.media_type || entry.type || 'movie').toLowerCase().trim();
          const mediaType = ['tv', 'show', 'shows', 'series', 'serie'].includes(rawType) ? 'series' : 'movie';
          const title = entry.title || entry.name || 'Sin título';
          const poster = entry.poster_url || entry.poster || '';
          const provider = entry.provider || entry.platform || 'netflix';
          const watchUrl = entry.watch_url || entry.web_url || entry.url || '';
          const overview = entry.overview || entry.synopsis || entry.description || '';
          const year = entry.year ?? entry.release_year ?? null;
          return {
            ...entry,
            title,
            name: entry.name || title,
            type: mediaType,
            media_type: mediaType,
            poster: entry.poster || poster,
            poster_url: poster,
            provider,
            platform: entry.platform || provider,
            overview,
            description: entry.description || overview,
            year,
            release_year: entry.release_year ?? year,
            watch_url: watchUrl,
            web_url: entry.web_url || watchUrl,
          };
        });

        if (data && data.length > 0) {
          // Cruzar con archivos .mp4 ya disponibles o en descarga en /var/www/html/storage/media/
          let enriched = data;
          try {
            const listRes = await api.get('/download', { params: { action: 'list' } });
            const workerItems = Array.isArray(listRes?.data?.items) ? listRes.data.items : [];
            if (workerItems.length > 0) {
              const byKey = new Map();
              workerItems.forEach((wi) => {
                if (wi?.unique_id) byKey.set(`id:${String(wi.unique_id).toLowerCase()}`, wi);
                if (wi?.base_safe_title) byKey.set(String(wi.base_safe_title).toLowerCase(), wi);
                if (wi?.safe_title) byKey.set(String(wi.safe_title).toLowerCase(), wi);
                if (wi?.title) byKey.set(sanitizeTitleKey(wi.title, wi.unique_id), wi);
                if (wi?.title) byKey.set(sanitizeTitleKey(wi.title), wi);
              });

              enriched = data.map((entry) => {
                const entryUniqueId = String(
                  entry.unique_id || entry.external_id || entry.tmdb_id || entry.title_id || entry.id || ''
                ).trim();
                const match =
                  (entryUniqueId ? byKey.get(`id:${entryUniqueId.toLowerCase()}`) : null) ||
                  byKey.get(sanitizeTitleKey(entry.title, entryUniqueId)) ||
                  byKey.get(sanitizeTitleKey(entry.title));
                if (!match) return entry;
                if (match.available || match.status === 'available') {
                  return {
                    ...entry,
                    is_already_downloaded: true,
                    is_downloading: false,
                    is_in_queue: false,
                    download_status: 'AVAILABLE',
                    progress: 100,
                    localFilePath: match.path || entry.localFilePath,
                    filePath: match.path || entry.filePath,
                    file_path: match.path || entry.file_path,
                    mediaUrl: match.media_url || entry.mediaUrl,
                  };
                }
                if (match.downloading || match.status === 'downloading') {
                  startWorkerPolling(entry, match.filename || null);
                  return {
                    ...entry,
                    is_downloading: true,
                    is_in_queue: false,
                    is_already_downloaded: false,
                    download_status: 'DOWNLOADING',
                    progress: typeof match.progress === 'number' ? match.progress : 0,
                  };
                }
                return entry;
              });
            }
          } catch {
            // Si /api/download.php no responde en entorno local, mostrar resultados normalmente
          }
          if (requestId === searchRequestIdRef.current) {
            setResults(enriched);
          }
        } else if (requestId === searchRequestIdRef.current) {
          setResults([]);
        }
        if (requestId === searchRequestIdRef.current) {
          setSearchedOnce(true);
        }
      } catch (error) {
        if (requestId !== searchRequestIdRef.current) {
          return;
        }
        console.error('Error buscando:', error);
        setResults([]);
        setSearchedOnce(true);
      } finally {
        if (requestId === searchRequestIdRef.current) {
          setLoading(false);
        }
      }
    },
    [selectedProvider, sanitizeTitleKey, startWorkerPolling]
  );

  // Búsqueda en tiempo real con debounce
  useEffect(() => {
    const clean = (searchQuery || '').trim();
    if (skipNextDebounceQueryRef.current !== null && skipNextDebounceQueryRef.current === clean) {
      skipNextDebounceQueryRef.current = null;
      return;
    }
    const timer = setTimeout(() => {
      handleSearch(clean, selectedProvider);
    }, clean ? 350 : 0);
    return () => clearTimeout(timer);
  }, [searchQuery, selectedProvider, handleSearch]);

  // Manejador del submit de búsqueda (Enter o Clic en Lupa)
  const handleSearchSubmit = (e) => {
    if (e) e.preventDefault();
    const clean = (searchQuery || '').trim();
    skipNextDebounceQueryRef.current = clean;
    handleSearch(clean, selectedProvider);
  };

  // Click en Chip de sugerencia
  const handleSelectChip = (chipTitle) => {
    skipNextDebounceQueryRef.current = chipTitle.trim();
    setSearchQuery(chipTitle);
    handleSearch(chipTitle, selectedProvider);
  };

  // Limpiar búsqueda
  const handleClearSearch = () => {
    skipNextDebounceQueryRef.current = '';
    setSearchQuery('');
    handleSearch('', selectedProvider);
  };

  // Abrir modal de confirmación o lanzar descarga
  const handleOpenDownloadModal = (item) => {
    const assignedProvider = resolveTargetProvider(item);
    const uniqueId = item.unique_id || item.id || `ott_${Date.now()}`;
    setConfirmItem({
      ...item,
      assignedProvider,
    });
    setDownloadQuality('1080p');
    setTargetFolder(`/storage/media/${assignedProvider}/${uniqueId}`);
  };

    // Iniciar descarga directa rápida tipo FlixGrab
  const handleQuickDownload = async (item) => {
    if (!item || !item.title) return;
    if (submittingTitles[item.title] || item.is_downloading) {
      console.log('[FlixGrab] Descarga ya en curso para:', item.title);
      return;
    }

    const assignedProvider = resolveTargetProvider(item);
    const uniqueId = item.unique_id || item.id || `ott_${Date.now()}`;
    const slug = (item.title || 'media').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
    const dynamicFolder = `/storage/media/${assignedProvider}/${uniqueId}`;
    const dynamicFilePath = `/var/www/html/storage/media/${assignedProvider}/${uniqueId}/${slug}.mp4`;

    setSubmittingTitles((prev) => ({ ...prev, [item.title]: true }));

    // Actualizar visualmente la tarjeta de inmediato para reflejar descarga activa
    setResults((prev) =>
      prev.map((r) =>
        r.id === item.id || r.title === item.title
          ? { ...r, is_downloading: true, is_in_queue: false, is_already_downloaded: false, localFilePath: dynamicFilePath }
          : r
      )
    );

    if (showToast) {
      showToast(
        'success',
        `Descarga de "${item.title}" iniciada hacia ${dynamicFolder} (${assignedProvider.toUpperCase()}).`,
        'FlixGrab Ingesta Activa'
      );
    }

    const payload = {
      title: item.title,
      original_title: item.original_title || item.title,
      provider: assignedProvider,
      media_type: item.media_type || 'movie',
      poster_url: item.poster_url || item.poster,
      quality: '1080p',
      target_folder: dynamicFolder,
      overview: item.overview,
      year: item.year,
      id: item.id,
    };

    try {
      const res = await api.post('/admin/ott-providers/download', payload);
      const t = res?.data?.task;
      if (t) {
        const finalPath = t.output_file || t.file_path || dynamicFilePath;
        setResults((prev) =>
          prev.map((r) =>
            r.id === item.id || r.title === item.title
              ? { ...r, is_downloading: true, localFilePath: finalPath, filePath: finalPath, file_path: finalPath, local_file_path: finalPath }
              : r
          )
        );
        if (onTaskCreated) {
          onTaskCreated(t);
        }
      }
    } catch (err) {
      console.warn('[FlixGrab] Error iniciando descarga en servidor:', err);
      setResults((prev) =>
        prev.map((r) =>
          r.id === item.id || r.title === item.title
            ? { ...r, is_downloading: false }
            : r
        )
      );
    } finally {
      setSubmittingTitles((prev) => {
        const next = { ...prev };
        delete next[item.title];
        return next;
      });
    }
  };

  // Confirmar y despachar la tarea desde el modal
  const handleConfirmDownload = async () => {
    if (!confirmItem) return;

    const assignedProvider = confirmItem.assignedProvider || resolveTargetProvider(confirmItem);
    const strictFolder =
      targetFolder && targetFolder.includes(`/media/${assignedProvider}`)
        ? targetFolder
        : `/storage/media/${assignedProvider}`;

    setSubmittingDownload(true);
    try {
      const payload = {
        title: confirmItem.title,
        original_title: confirmItem.original_title || confirmItem.title,
        provider: assignedProvider,
        media_type: confirmItem.media_type || 'movie',
        poster_url: confirmItem.poster_url || confirmItem.poster,
        quality: downloadQuality,
        target_folder: strictFolder,
        overview: confirmItem.overview,
        year: confirmItem.year,
        id: confirmItem.id,
      };

      const res = await api.post('/admin/ott-providers/download', payload);
      const createdTask = res?.data?.task || res?.data;

      setResults((prev) =>
        prev.map((r) =>
          r.id === confirmItem.id || r.title === confirmItem.title
            ? { ...r, is_downloading: true, is_in_queue: false, is_already_downloaded: false }
            : r
        )
      );

      if (showToast) {
        showToast(
          'success',
          `Descarga de "${confirmItem.title}" iniciada hacia ${strictFolder} (${assignedProvider.toUpperCase()}).`,
          'Descarga Encolada'
        );
      }

      if (createdTask && onTaskCreated) {
        onTaskCreated(createdTask);
      }

      setConfirmItem(null);
    } catch (err) {
      console.warn('Error en handleConfirmDownload:', err);
      if (showToast) {
        showToast('error', `Error iniciando descarga para "${confirmItem.title}".`, 'Error');
      }
      setConfirmItem(null);
    } finally {
      setSubmittingDownload(false);
    }
  };

  // Filtrado en memoria por tipo de medio
  const filteredResults = useMemo(() => {
    if (mediaTypeFilter === 'all') return results;
    return results.filter((item) => {
      const rawType = String(item.media_type || item.type || 'movie').toLowerCase().trim();
      const normalized = ['tv', 'show', 'shows', 'series', 'serie'].includes(rawType) ? 'series' : 'movie';
      return normalized === mediaTypeFilter;
    });
  }, [results, mediaTypeFilter]);

  return (
    <div className="bg-[#181818] border border-zinc-800 rounded-2xl p-6 shadow-2xl space-y-6">
      {/* Cabecera de la sección Buscador FlixGrab */}
      <div className="flex flex-col md:flex-row md:items-center justify-between gap-4 pb-4 border-b border-zinc-800/80">
        <div>
          <div className="flex items-center gap-2">
            <span className="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-[10px] font-mono uppercase tracking-wider bg-red-600/20 text-red-400 border border-red-500/30">
              <Sparkles className="w-3 h-3 text-red-400" />
              FlixGrab Engine On-Demand
            </span>
            <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-mono bg-emerald-500/15 text-emerald-400 border border-emerald-500/30">
              <Zap className="w-2.5 h-2.5" />
              Ingesta Fibra Óptica
            </span>
          </div>
          <h2 className="text-xl font-black text-white flex items-center gap-2 mt-1 tracking-tight">
            <Search className="w-5 h-5 text-[#E50914]" />
            Buscador Integrado FlixGrab
          </h2>
          <p className="text-xs text-zinc-400 max-w-2xl mt-0.5">
            Busca cualquier película o serie en Netflix, Disney+, Max o Prime Video y ordénala inmediatamente para almacenamiento e ingesta local On-Net.
          </p>
        </div>

        {/* Contador de resultados */}
        <div className="flex items-center gap-2 self-start md:self-auto">
          <span className="text-xs text-zinc-400">Resultados encontrados:</span>
          <span className="px-3 py-1 rounded-lg text-xs font-mono font-bold bg-zinc-900 border border-zinc-800 text-white">
            {filteredResults.length} títulos
          </span>
        </div>
      </div>

      {/* Barra de Búsqueda Interactiva & Filtros */}
      <form onSubmit={handleSearchSubmit} className="space-y-3">
        <div className="flex flex-col sm:flex-row items-stretch sm:items-center gap-3">
          {/* Campo de búsqueda con spinner sutil */}
          <div className="relative flex-1">
            <div className="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-zinc-400">
              {loading ? (
                <RefreshCw className="w-4 h-4 text-red-500 animate-spin" />
              ) : (
                <Search className="w-4 h-4 text-zinc-400" />
              )}
            </div>
            <input
              type="text"
              value={searchQuery}
              onChange={(e) => setSearchQuery(e.target.value)}
              placeholder="Buscar en plataformas OTT (ej: The Witcher, Stranger Things)..."
              className="w-full pl-10 pr-10 py-3 bg-[#111827]/80 border border-zinc-800 rounded-xl text-sm text-white placeholder-zinc-500 focus:outline-none focus:border-red-500 focus:ring-1 focus:ring-red-500 transition-all shadow-inner"
            />
            {loading && (
              <div className="absolute inset-y-0 right-10 flex items-center pointer-events-none">
                <span className="text-[11px] font-mono text-zinc-400 animate-pulse mr-1">Buscando en catálogo OTT...</span>
              </div>
            )}
            {searchQuery && (
              <button
                type="button"
                onClick={handleClearSearch}
                className="absolute inset-y-0 right-0 pr-3 flex items-center text-zinc-400 hover:text-white transition-colors cursor-pointer"
                title="Limpiar búsqueda"
              >
                <X className="w-4 h-4" />
              </button>
            )}
          </div>

          {/* Selector de plataforma */}
          <div className="relative sm:w-64 shrink-0">
            <select
              value={selectedProvider}
              onChange={(e) => setSelectedProvider(e.target.value)}
              className="w-full px-3.5 py-3 bg-[#111827]/80 border border-zinc-800 rounded-xl text-xs font-semibold text-zinc-200 focus:outline-none focus:border-red-500 cursor-pointer appearance-none pr-8 shadow-inner"
            >
              <option value="all">Todas las Plataformas OTT</option>
              <option value="netflix">Netflix</option>
              <option value="disney">Disney+</option>
              <option value="hbo_max">Max (HBO)</option>
              <option value="amazon_prime">Prime Video</option>
              <option value="apple_tv">Apple TV+</option>
              <option value="paramount">Paramount+</option>
            </select>
            <div className="absolute inset-y-0 right-0 pr-3 flex items-center pointer-events-none text-zinc-400">
              <Filter className="w-3.5 h-3.5" />
            </div>
          </div>
        </div>

        {/* Chips de Sugerencias Populares */}
        <div className="flex items-center gap-1.5 flex-wrap pt-1">
          <span className="text-[11px] text-zinc-400 font-semibold uppercase tracking-wider mr-1">
            Sugerencias:
          </span>
          {SUGGESTION_CHIPS.map((chip) => (
            <button
              key={chip}
              type="button"
              onClick={() => handleSelectChip(chip)}
              className={`px-2.5 py-1 rounded-lg text-[11px] font-medium transition-all cursor-pointer ${
                searchQuery.toLowerCase() === chip.toLowerCase()
                  ? 'bg-red-600 text-white shadow-sm shadow-red-950/40'
                  : 'bg-zinc-900/90 text-zinc-300 hover:text-white hover:bg-zinc-800 border border-zinc-800'
              }`}
            >
              {chip}
            </button>
          ))}
        </div>

        {/* Píldoras de filtro por tipo de medio */}
        <div className="flex items-center gap-2 pt-1 border-t border-zinc-800/60">
          <span className="text-[11px] text-zinc-400 uppercase tracking-wider font-semibold mr-1">
            Tipo:
          </span>
          <button
            type="button"
            onClick={() => setMediaTypeFilter('all')}
            className={`px-3 py-1 rounded-lg text-xs font-medium transition-all cursor-pointer ${
              mediaTypeFilter === 'all'
                ? 'bg-zinc-700 text-white shadow-sm'
                : 'bg-zinc-900/80 text-zinc-400 hover:text-zinc-200 border border-zinc-800'
            }`}
          >
            Todos
          </button>
          <button
            type="button"
            onClick={() => setMediaTypeFilter('movie')}
            className={`flex items-center gap-1.5 px-3 py-1 rounded-lg text-xs font-medium transition-all cursor-pointer ${
              mediaTypeFilter === 'movie'
                ? 'bg-red-600 text-white shadow-sm shadow-red-950/40'
                : 'bg-zinc-900/80 text-zinc-400 hover:text-zinc-200 border border-zinc-800'
            }`}
          >
            <Film className="w-3.5 h-3.5" />
            <span>Películas</span>
          </button>
          <button
            type="button"
            onClick={() => setMediaTypeFilter('series')}
            className={`flex items-center gap-1.5 px-3 py-1 rounded-lg text-xs font-medium transition-all cursor-pointer ${
              mediaTypeFilter === 'series'
                ? 'bg-red-600 text-white shadow-sm shadow-red-950/40'
                : 'bg-zinc-900/80 text-zinc-400 hover:text-zinc-200 border border-zinc-800'
            }`}
          >
            <Tv className="w-3.5 h-3.5" />
            <span>Series</span>
          </button>
        </div>
        {searchNotice && (
          <div className="flex items-center gap-2 px-3 py-2 rounded-lg bg-amber-500/10 border border-amber-500/30 text-amber-300 text-xs">
            <AlertCircle className="w-4 h-4 shrink-0" />
            <span>{searchNotice}</span>
          </div>
        )}
      </form>

      {/* Cuadrícula de Resultados FlixGrab */}
      {loading && results.length === 0 ? (
        <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6 gap-4">
          {[...Array(6)].map((_, i) => (
            <div
              key={i}
              className="bg-[#141414] border border-zinc-800/80 rounded-xl p-3 space-y-3 animate-pulse"
            >
              <div className="aspect-[2/3] bg-zinc-800/60 rounded-lg" />
              <div className="h-4 bg-zinc-800/60 rounded w-3/4" />
              <div className="h-3 bg-zinc-800/40 rounded w-1/2" />
              <div className="h-8 bg-zinc-800/60 rounded-lg w-full mt-2" />
            </div>
          ))}
        </div>
      ) : filteredResults.length > 0 ? (
        <div className={`grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6 gap-4 transition-opacity duration-150 ${loading ? 'opacity-75' : 'opacity-100'}`}>
          {filteredResults.map((item) => {
            const isSeries = (item.media_type || item.type) === 'series';

                        // Comprobar si hay una tarea en curso o completada para este título
            const taskPool = (allTasks && allTasks.length > 0) ? allTasks : activeDownloadingTasks;
            const activeMatch = taskPool.find(
              (t) =>
                (t.title && item.title && t.title.toLowerCase().trim() === item.title.toLowerCase().trim()) ||
                (t.id && item.id && (String(t.id) === String(item.id) || t.external_id === item.id))
            );

            const isCompleted = Boolean(
              item.is_already_downloaded ||
              item.status === 'En Catálogo' ||
              (activeMatch && (activeMatch.status === 'completed' || Number(activeMatch.progress) >= 100))
            );

            const isFailed = Boolean(
              !isCompleted && activeMatch && (activeMatch.status === 'failed' || activeMatch.status === 'cancelled')
            );

            const isDownloading = !isCompleted && !isFailed && Boolean(
              (item.is_downloading && (!activeMatch || activeMatch.status === 'downloading')) ||
              item.status === 'Descargando' ||
              (activeMatch && activeMatch.status === 'downloading')
            );

            const isInQueue = !isCompleted && !isFailed && !isDownloading && Boolean(
              item.is_in_queue ||
              (activeMatch && activeMatch.status === 'pending')
            );

            const progressVal = isCompleted
              ? 100
              : (activeMatch?.progress !== undefined ? Number(activeMatch.progress) : (item.progress || 15.0));

            // Clave crítica: Resolver filePath para reproducción On-Net local
            const assignedProvider = resolveTargetProvider(item);
            const uniqueId = item.unique_id || item.id || `ott_${Date.now()}`;
            const slug = (item.title || 'media').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
            const filePath = activeMatch?.file_path || activeMatch?.output_file || item.localFilePath || item.filePath || item.local_file_path || item.file_path || `/var/www/html/storage/media/${assignedProvider}/${uniqueId}/${slug}.mp4`;

            return (
              <div
                key={item.id || item.title}
                data-title={item.title}
                data-filepath={filePath}
                className="bg-[#141414] border border-zinc-800/90 hover:border-zinc-700 rounded-xl p-3 flex flex-col justify-between transition-all duration-200 group shadow-lg hover:shadow-black/70 relative overflow-hidden"
              >
                <div>
                  {/* Carátula vertical con badges (clic para reproducir URL /watch/{ID} en reproductor HLS) */}
                  <div
                    role="button"
                    tabIndex={0}
                    onClick={() => handlePlayNormalizedWatch(item)}
                    onKeyDown={(e) => {
                      if (e.key === 'Enter' || e.key === ' ') {
                        e.preventDefault();
                        handlePlayNormalizedWatch(item);
                      }
                    }}
                    title={`Seleccionar y reproducir "${item.title}" en reproductor HLS (/watch/{ID})`}
                    className="relative aspect-[2/3] w-full rounded-lg overflow-hidden bg-zinc-900 border border-zinc-800/80 shadow-inner group cursor-pointer"
                  >
                    <img
                      src={item.poster_url || item.poster || `/api/media/poster?title=${encodeURIComponent(item.title)}`}
                      alt={item.title}
                      loading="lazy"
                      className="w-full h-full object-cover transition-transform duration-300 group-hover:scale-105"
                      onError={(e) => {
                        e.target.onerror = null;
                        e.target.src = `/api/media/poster?title=${encodeURIComponent(item.title)}`;
                      }}
                    />

                    {/* Overlay interactivo de Play HLS al pasar el cursor */}
                    <div className="absolute inset-0 z-20 flex items-center justify-center bg-black/45 opacity-0 group-hover:opacity-100 transition-opacity duration-200">
                      <span className="w-12 h-12 rounded-full bg-[#E50914]/90 hover:bg-[#E50914] text-white flex items-center justify-center shadow-xl shadow-red-950/60 scale-95 group-hover:scale-100 transition-transform">
                        <Play className="w-5 h-5 fill-white ml-0.5" />
                      </span>
                    </div>

                    {/* Gradientes */}
                    <div className="absolute inset-x-0 top-0 h-14 bg-gradient-to-b from-black/80 via-black/40 to-transparent pointer-events-none" />
                    <div className="absolute inset-x-0 bottom-0 h-16 bg-gradient-to-t from-black/90 via-black/40 to-transparent pointer-events-none" />

                    {/* Badge superior de plataforma */}
                    <div className="absolute top-2 left-2 z-10">
                      <PlatformMiniBadge provider={item.provider} />
                    </div>

                    {/* Badge de Serie/Película */}
                    <div className="absolute top-2 right-2 z-10">
                      <span className="inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-[10px] font-semibold bg-black/70 text-zinc-300 border border-zinc-700/50 backdrop-blur-md">
                        {isSeries ? <Tv className="w-2.5 h-2.5" /> : <Film className="w-2.5 h-2.5" />}
                        {isSeries ? 'Serie' : 'Película'}
                      </span>
                    </div>

                    {/* Temporadas */}
                    {isSeries && item.seasons_count && (
                      <div className="absolute bottom-2 left-2 z-10">
                        <span className="text-[10px] font-mono font-bold px-1.5 py-0.5 rounded bg-zinc-950/80 text-zinc-200 border border-zinc-800/80">
                          {item.seasons_count} {item.seasons_count === 1 ? 'Temp' : 'Temps'}
                        </span>
                      </div>
                    )}

                    {/* Año */}
                    {item.year && (
                      <div className="absolute bottom-2 right-2 z-10">
                        <span className="text-[10px] font-mono text-zinc-300 bg-black/80 px-1.5 py-0.5 rounded border border-zinc-800/50">
                          {item.year}
                        </span>
                      </div>
                    )}
                  </div>

                  {/* Metadatos */}
                  <div className="mt-2.5 space-y-1">
                    <h3
                      className="font-bold text-xs text-white truncate leading-snug group-hover:text-red-400 transition-colors"
                      title={item.title}
                    >
                      {item.title}
                    </h3>
                    <div className="text-[11px] text-zinc-400 truncate font-medium">
                      {item.genre || (isSeries ? 'Serie Original' : 'Largometraje')}
                    </div>
                    <p className="text-[11px] text-zinc-500 line-clamp-2 leading-relaxed">
                      {item.overview || 'Sin descripción disponible para este medio.'}
                    </p>
                  </div>
                </div>

                {/* Botón de Acción Principal Semántico según Estado */}
                <div className="mt-3 pt-2 border-t border-zinc-800/80 space-y-1.5">
                  {isCompleted ? (
                    // Estado 1: Verde brillante con check "✓ Disponible" + "▶ Reproducción Local On-Net"
                    <div className="space-y-1.5">
                      <button
                        type="button"
                        data-path={filePath}
                        onClick={(e) => {
                          e.preventDefault();
                          handleOpenPlayer({ ...item, filePath: filePath, localFilePath: filePath, file_path: filePath });
                        }}
                        className="flex items-center justify-center gap-1.5 w-full py-1.5 px-2 rounded-lg text-xs font-bold bg-emerald-600/25 hover:bg-emerald-600/35 text-emerald-300 border border-emerald-500/40 transition-all shadow-sm active:scale-95 cursor-pointer"
                        title="Video descargado y disponible en el servidor. Haz clic para reproducir."
                      >
                        <Check className="w-3.5 h-3.5 text-emerald-400 shrink-0" />
                        <span className="truncate">✓ Disponible</span>
                      </button>
                      <button
                        type="button"
                        data-path={filePath}
                        onClick={(e) => {
                          e.preventDefault();
                          handleOpenPlayer({ ...item, filePath: filePath, localFilePath: filePath, file_path: filePath });
                        }}
                        className="flex items-center justify-center gap-1.5 w-full py-1.5 px-2 rounded-lg text-[11px] font-bold bg-sky-950/80 hover:bg-sky-900/90 text-sky-300 border border-sky-500/40 transition-all shadow-sm active:scale-95 cursor-pointer"
                        title="Reproducción directa On-Net desde el nodo perimetral"
                      >
                        <Play className="w-3 h-3 fill-sky-400 text-sky-400 shrink-0" />
                        <span className="truncate">▶ Reproducción Local On-Net</span>
                      </button>
                    </div>
                  ) : isDownloading ? (
                    // Estado 2: Descargando... con indicador y barra en tiempo real
                    <div className="w-full space-y-1 p-1 bg-zinc-950/70 rounded-lg border border-zinc-800/60">
                      <div className="flex items-center justify-between text-[11px] font-mono px-1">
                        <span className="text-sky-400 font-bold flex items-center gap-1">
                          <RefreshCw className="w-3 h-3 animate-spin text-sky-400" />
                          Descargando...
                        </span>
                        <span className="text-white font-black">
                          {typeof progressVal === 'number' && progressVal > 0 ? `${progressVal.toFixed(1)}%` : '...'}
                        </span>
                      </div>
                      <div className="w-full bg-zinc-800 rounded-full h-1.5 overflow-hidden">
                        <div
                          className={`bg-gradient-to-r from-sky-500 to-emerald-400 h-full rounded-full transition-all duration-300 ${
                            Number(progressVal) <= 0 ? 'animate-pulse' : ''
                          }`}
                          style={{ width: `${Math.min(100, Math.max(15, Number(progressVal) || 25))}%` }}
                        />
                      </div>
                    </div>
                  ) : isInQueue ? (
                    // Estado 3: En Cola (Ámbar) con acceso directo al monitor de descargas
                    <button
                      type="button"
                      onClick={() => {
                        if (onNavigateToDownloads) onNavigateToDownloads();
                      }}
                      className={`flex items-center justify-center gap-1.5 w-full py-2 px-2 rounded-lg text-xs font-semibold bg-amber-600/20 text-amber-300 border border-amber-500/40 shadow-sm ${
                        onNavigateToDownloads ? 'hover:bg-amber-600/30 cursor-pointer transition-colors' : 'cursor-default'
                      }`}
                      title={onNavigateToDownloads ? 'Ir al monitor de estado de descargas' : 'Descarga encolada en FlixGrab'}
                    >
                      <RefreshCw className="w-3.5 h-3.5 animate-spin text-amber-400 shrink-0" />
                      <span className="truncate">En Cola FlixGrab...</span>
                    </button>
                  ) : (
                    // Estado 4: Reproducir /watch/{ID} en reproductor HLS + Descargar + Credenciales
                    <div className="space-y-1.5">
                      <button
                        type="button"
                        onClick={() => handlePlayNormalizedWatch(item)}
                        className="flex items-center justify-center gap-1.5 w-full py-1.5 px-2.5 rounded-lg text-xs font-bold transition-all shadow-md bg-sky-600/25 hover:bg-sky-600/40 text-sky-300 border border-sky-500/40 active:scale-95 cursor-pointer"
                        title="Reproducir URL normalizada /watch/{ID} en reproductor HLS"
                      >
                        <Play className="w-3.5 h-3.5 fill-sky-300 text-sky-300 shrink-0" />
                        <span className="truncate">Reproducir HLS</span>
                      </button>
                      <div className="flex items-center gap-1.5">
                        <button
                          type="button"
                          disabled={Boolean(submittingTitles[String(item.id || item.unique_id || item.title)])}
                          onClick={() => startFlixGrabDownload(item)}
                          className="flex items-center justify-center gap-1.5 flex-1 min-w-0 py-2 px-2.5 rounded-lg text-xs font-bold transition-all shadow-md shadow-red-950/40 bg-gradient-to-r from-[#E50914] to-orange-600 hover:from-red-600 hover:to-orange-500 text-white active:scale-95 disabled:opacity-60 disabled:cursor-wait cursor-pointer"
                          title="Descargar video completo (.mp4) vía POST /api/download.php"
                        >
                          {submittingTitles[String(item.id || item.unique_id || item.title)] ? (
                            <>
                              <RefreshCw className="w-3.5 h-3.5 text-white animate-spin shrink-0" />
                              <span className="truncate">Descargando...</span>
                            </>
                          ) : (
                            <>
                              <DownloadCloud className="w-3.5 h-3.5 text-white shrink-0" />
                              <span className="truncate">Descargar</span>
                            </>
                          )}
                        </button>
                        <button
                          type="button"
                          onClick={() => handleOpenAccessModal(item)}
                          className="p-2 rounded-lg bg-zinc-900 hover:bg-zinc-800 text-zinc-300 hover:text-amber-400 border border-zinc-700/80 transition-colors shrink-0 cursor-pointer"
                          title="Ver URL directa y credenciales de la plataforma"
                        >
                          <KeyRound className="w-3.5 h-3.5" />
                        </button>
                      </div>
                    </div>
                  )}
                </div>
              </div>
            );
          })}
        </div>
      ) : (
        // Estado vacío
        <div className="text-center py-12 px-4 border border-dashed border-zinc-800 rounded-xl space-y-3 bg-[#141414]/50">
          <Search className="w-8 h-8 text-zinc-600 mx-auto" />
          <h3 className="text-sm font-semibold text-zinc-300">
            {searchQuery ? `No se encontraron resultados para "${searchQuery}"` : 'Búsqueda On-Demand FlixGrab'}
          </h3>
          <p className="text-xs text-zinc-400 max-w-md mx-auto">
            {searchQuery
              ? 'Prueba buscando con otra palabra clave como "The Witcher" o "Stranger Things".'
              : 'Escribe un título en el buscador o pulsa una de las sugerencias para ver películas y series listas para descargar.'}
          </p>
          {searchQuery && (
            <button
              type="button"
              onClick={handleClearSearch}
              className="inline-flex items-center gap-1.5 px-3 py-1.5 bg-zinc-800 hover:bg-zinc-700 text-zinc-200 text-xs font-medium rounded-lg transition-colors cursor-pointer"
            >
              <X className="w-3.5 h-3.5 text-zinc-400" />
              <span>Limpiar Búsqueda</span>
            </button>
          )}
        </div>
      )}

      {/* Modal de Reproducción On-Net Embebido */}
      <OttPlayerModal
        isOpen={Boolean(activePlayerMedia)}
        onClose={() => setActivePlayerMedia(null)}
        media={activePlayerMedia}
      />

      {/* Modal Pequeño: Enlace directo y Credenciales Visuales de Plataforma OTT */}
      {accessModalItem && (
        <div
          onClick={handleCloseAccessModal}
          className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/75 backdrop-blur-sm animate-in fade-in duration-150"
        >
          <div
            onClick={(e) => e.stopPropagation()}
            className="bg-[#16161a] border border-zinc-800 rounded-2xl w-full max-w-md shadow-2xl overflow-hidden animate-in zoom-in-95 duration-150"
          >
            {/* Barra superior de acento de color de plataforma */}
            <div
              className="h-1.5 w-full"
              style={{ backgroundColor: accessModalData?.platform_color || '#E50914' }}
            />

            {/* Cabecera compacta */}
            <div className="p-4 border-b border-zinc-800/90 flex items-center justify-between gap-3">
              <div className="flex items-center gap-3 min-w-0">
                <img
                  src={accessModalItem.poster_url || accessModalItem.poster || `/api/media/poster?title=${encodeURIComponent(accessModalItem.title)}`}
                  alt={accessModalItem.title}
                  className="w-11 h-16 object-cover rounded-lg border border-zinc-700/70 shrink-0 bg-zinc-900"
                  onError={(e) => {
                    e.target.onerror = null;
                    e.target.src = `/api/media/poster?title=${encodeURIComponent(accessModalItem.title)}`;
                  }}
                />
                <div className="min-w-0 space-y-1">
                  <div className="flex items-center gap-1.5 flex-wrap">
                    <PlatformMiniBadge provider={accessModalData?.provider || accessModalItem.assignedProvider || accessModalItem.provider} />
                    <span className="text-[10px] text-zinc-400 font-mono">
                      {(accessModalItem.media_type || accessModalItem.type) === 'series' ? 'Serie' : 'Película'}
                      {accessModalItem.year ? ` • ${accessModalItem.year}` : ''}
                    </span>
                  </div>
                  <h3 className="font-bold text-sm text-white truncate" title={accessModalItem.title}>
                    {accessModalItem.title}
                  </h3>
                </div>
              </div>
              <button
                type="button"
                onClick={handleCloseAccessModal}
                className="text-zinc-400 hover:text-white p-1.5 rounded-lg hover:bg-zinc-800 transition-colors shrink-0 cursor-pointer"
                title="Cerrar"
              >
                <X className="w-4 h-4" />
              </button>
            </div>

            {/* Cuerpo compacto */}
            <div className="p-4 space-y-3.5 select-text">
              {accessModalLoading ? (
                <div className="py-8 flex flex-col items-center justify-center gap-2.5 text-zinc-400">
                  <RefreshCw className="w-5 h-5 text-red-500 animate-spin" />
                  <span className="text-xs font-medium">Extrayendo enlace y credenciales...</span>
                </div>
              ) : (
                <>
                  {accessModalError && (
                    <div className="flex items-start gap-2 p-2.5 rounded-xl bg-red-950/60 border border-red-500/30 text-red-300 text-xs">
                      <AlertCircle className="w-4 h-4 shrink-0 mt-0.5 text-red-400" />
                      <span>{accessModalError}</span>
                    </div>
                  )}

                  {accessJsonSavedPath && (
                    <div className="flex items-start gap-2 p-2.5 rounded-xl bg-emerald-950/60 border border-emerald-500/30 text-emerald-300 text-xs">
                      <CheckCircle2 className="w-4 h-4 shrink-0 mt-0.5 text-emerald-400" />
                      <div className="min-w-0">
                        <p className="font-semibold">Guardado correctamente en MediaImporter</p>
                        <p className="text-[11px] font-mono text-emerald-200/90 break-all">{accessJsonSavedPath}</p>
                      </div>
                    </div>
                  )}

                  {/* 1. URL extraída de la serie / película */}
                  <div className="space-y-1.5">
                    <div className="flex items-center justify-between gap-2">
                      <label className="text-[11px] font-semibold uppercase tracking-wider text-zinc-400 flex items-center gap-1.5">
                        <Link2 className="w-3.5 h-3.5 text-red-400" />
                        <span>
                          URL de la {(accessModalItem.media_type || accessModalItem.type) === 'series' ? 'serie' : 'película'}
                        </span>
                      </label>
                      {accessModalData?.url && (
                        <span
                          className={`text-[10px] font-mono px-1.5 py-0.5 rounded border ${
                            accessModalData.is_direct_url
                              ? 'bg-emerald-950/70 text-emerald-300 border-emerald-500/30'
                              : 'bg-amber-950/70 text-amber-300 border-amber-500/30'
                          }`}
                        >
                          {accessModalData.is_direct_url ? 'Enlace directo' : 'Búsqueda en plataforma'}
                        </span>
                      )}
                    </div>
                    <div className="flex items-center gap-1.5">
                      <input
                        type="text"
                        readOnly
                        value={accessModalData?.url || accessModalItem.web_url || ''}
                        onFocus={(e) => e.target.select()}
                        placeholder="Sin URL disponible"
                        className="flex-1 min-w-0 bg-zinc-950 border border-zinc-800 rounded-lg px-2.5 py-2 text-[11px] font-mono text-sky-300 focus:outline-none focus:border-red-500/60"
                      />
                      <button
                        type="button"
                        disabled={!(accessModalData?.url || accessModalItem.web_url)}
                        onClick={() => handleCopyAccessField('url', accessModalData?.url || accessModalItem.web_url)}
                        className="px-2.5 py-2 rounded-lg bg-zinc-900 hover:bg-zinc-800 border border-zinc-700/80 text-zinc-300 hover:text-white transition-colors disabled:opacity-40 cursor-pointer shrink-0"
                        title="Copiar URL"
                      >
                        {copiedField === 'url' ? (
                          <Check className="w-3.5 h-3.5 text-emerald-400" />
                        ) : (
                          <Copy className="w-3.5 h-3.5" />
                        )}
                      </button>
                    </div>
                  </div>

                  {/* 2. Usuario y Contraseña Visual de la Plataforma */}
                  <div className="bg-zinc-950/80 border border-zinc-800/90 rounded-xl p-3 space-y-2.5">
                    <div className="flex items-center justify-between">
                      <span className="text-[11px] font-bold text-zinc-200 flex items-center gap-1.5">
                        <KeyRound className="w-3.5 h-3.5 text-amber-400" />
                        <span>Acceso {accessModalData?.platform_name || 'Plataforma'}</span>
                      </span>
                      <span
                        className={`inline-flex items-center gap-1 text-[10px] font-semibold px-2 py-0.5 rounded-full border ${
                          accessModalData?.account?.connected
                            ? 'bg-emerald-950/70 text-emerald-300 border-emerald-500/30'
                            : 'bg-zinc-900 text-zinc-400 border-zinc-700'
                        }`}
                      >
                        <span
                          className={`w-1.5 h-1.5 rounded-full ${
                            accessModalData?.account?.connected ? 'bg-emerald-400' : 'bg-zinc-500'
                          }`}
                        />
                        {accessModalData?.account?.connected ? 'Conectada' : 'Sin vincular'}
                      </span>
                    </div>

                    {/* Usuario / Correo */}
                    <div className="space-y-1">
                      <span className="text-[10px] font-semibold uppercase tracking-wider text-zinc-400 flex items-center gap-1">
                        <User className="w-3 h-3 text-zinc-500" />
                        Usuario / Correo
                      </span>
                      <div className="flex items-center gap-1.5">
                        <input
                          type="text"
                          readOnly
                          value={accessModalData?.account?.username || 'No configurado'}
                          onFocus={(e) => {
                            if (accessModalData?.account?.username) e.target.select();
                          }}
                          className={`flex-1 min-w-0 bg-[#141418] border border-zinc-800 rounded-lg px-2.5 py-1.5 text-xs font-mono focus:outline-none ${
                            accessModalData?.account?.username ? 'text-white font-semibold' : 'text-zinc-500 italic'
                          }`}
                        />
                        {accessModalData?.account?.username && (
                          <button
                            type="button"
                            onClick={() => handleCopyAccessField('username', accessModalData.account.username)}
                            className="px-2 py-1.5 rounded-lg bg-zinc-900 hover:bg-zinc-800 border border-zinc-700/80 text-zinc-300 hover:text-white transition-colors cursor-pointer shrink-0"
                            title="Copiar usuario"
                          >
                            {copiedField === 'username' ? (
                              <Check className="w-3.5 h-3.5 text-emerald-400" />
                            ) : (
                              <Copy className="w-3.5 h-3.5" />
                            )}
                          </button>
                        )}
                      </div>
                    </div>

                    {/* Contraseña visual */}
                    <div className="space-y-1">
                      <span className="text-[10px] font-semibold uppercase tracking-wider text-zinc-400 flex items-center gap-1">
                        <KeyRound className="w-3 h-3 text-zinc-500" />
                        Contraseña
                      </span>
                      <div className="flex items-center gap-1.5">
                        <input
                          type={showAccessPassword || !accessModalData?.account?.password ? 'text' : 'password'}
                          readOnly
                          value={accessModalData?.account?.password || 'Sin contraseña guardada'}
                          onFocus={(e) => {
                            if (accessModalData?.account?.password) e.target.select();
                          }}
                          className={`flex-1 min-w-0 bg-[#141418] border border-zinc-800 rounded-lg px-2.5 py-1.5 text-xs font-mono focus:outline-none ${
                            accessModalData?.account?.password ? 'text-emerald-300 font-semibold' : 'text-zinc-500 italic'
                          }`}
                        />
                        {accessModalData?.account?.password && (
                          <>
                            <button
                              type="button"
                              onClick={() => setShowAccessPassword((prev) => !prev)}
                              className="px-2 py-1.5 rounded-lg bg-zinc-900 hover:bg-zinc-800 border border-zinc-700/80 text-zinc-300 hover:text-white transition-colors cursor-pointer shrink-0"
                              title={showAccessPassword ? 'Ocultar contraseña' : 'Mostrar contraseña'}
                            >
                              {showAccessPassword ? (
                                <EyeOff className="w-3.5 h-3.5" />
                              ) : (
                                <Eye className="w-3.5 h-3.5" />
                              )}
                            </button>
                            <button
                              type="button"
                              onClick={() => handleCopyAccessField('password', accessModalData.account.password)}
                              className="px-2 py-1.5 rounded-lg bg-zinc-900 hover:bg-zinc-800 border border-zinc-700/80 text-zinc-300 hover:text-white transition-colors cursor-pointer shrink-0"
                              title="Copiar contraseña"
                            >
                              {copiedField === 'password' ? (
                                <Check className="w-3.5 h-3.5 text-emerald-400" />
                              ) : (
                                <Copy className="w-3.5 h-3.5" />
                              )}
                            </button>
                          </>
                        )}
                      </div>
                      {!accessModalData?.account?.password && (
                        <p className="text-[10px] text-zinc-500 pt-0.5">
                          Guarda el usuario y contraseña de esta plataforma en la pestaña Plataformas → Ajustes → Credenciales.
                        </p>
                      )}
                    </div>
                  </div>
                </>
              )}
            </div>

            {/* Pie de acciones */}
            <div className="px-4 py-3 border-t border-zinc-800/90 bg-zinc-950/60 flex flex-wrap items-center justify-end gap-2">
              <button
                type="button"
                onClick={handleCloseAccessModal}
                className="px-3 py-2 text-xs font-semibold text-zinc-400 hover:text-white rounded-xl hover:bg-zinc-900 transition-colors cursor-pointer"
              >
                Cerrar
              </button>
              <button
                type="button"
                onClick={handleSaveAccessJson}
                disabled={accessModalLoading || savingAccessJson || !(accessModalData?.url || accessModalItem.web_url)}
                className={`inline-flex items-center gap-1.5 px-3 py-2 rounded-xl text-xs font-semibold border transition-all ${
                  accessModalLoading || savingAccessJson || !(accessModalData?.url || accessModalItem.web_url)
                    ? 'bg-zinc-900 border-zinc-800 text-zinc-500 cursor-not-allowed'
                    : accessJsonSavedPath
                      ? 'bg-emerald-950/70 border-emerald-500/40 text-emerald-300 hover:bg-emerald-900/70 cursor-pointer'
                      : 'bg-zinc-900 hover:bg-zinc-800 border-zinc-700 text-zinc-200 cursor-pointer'
                }`}
              >
                {savingAccessJson ? (
                  <>
                    <RefreshCw className="w-3.5 h-3.5 animate-spin" />
                    <span>Guardando...</span>
                  </>
                ) : accessJsonSavedPath ? (
                  <>
                    <Check className="w-3.5 h-3.5" />
                    <span>datos.json</span>
                  </>
                ) : (
                  <>
                    <Save className="w-3.5 h-3.5" />
                    <span>Guardar datos.json</span>
                  </>
                )}
              </button>
              <button
                type="button"
                onClick={() =>
                  startFlixGrabDownload(
                    accessModalItem,
                    accessModalData?.url || accessModalItem.web_url,
                    accessModalData?.title_id || accessModalItem.title_id
                  )
                }
                disabled={
                  accessModalLoading ||
                  !(accessModalData?.url || accessModalItem.web_url) ||
                  Boolean(submittingTitles[String(accessModalItem.id || accessModalItem.unique_id || accessModalItem.title)])
                }
                className={`inline-flex items-center gap-1.5 px-4 py-2 rounded-xl text-xs font-bold text-white shadow-md transition-all ${
                  accessModalLoading || !(accessModalData?.url || accessModalItem.web_url)
                    ? 'bg-zinc-800 text-zinc-500 cursor-not-allowed'
                    : 'bg-gradient-to-r from-[#E50914] to-orange-600 hover:from-red-600 hover:to-orange-500 active:scale-95 cursor-pointer'
                }`}
              >
                {submittingTitles[String(accessModalItem.id || accessModalItem.unique_id || accessModalItem.title)] ? (
                  <>
                    <RefreshCw className="w-3.5 h-3.5 animate-spin" />
                    <span>Encolando...</span>
                  </>
                ) : (
                  <>
                    <DownloadCloud className="w-3.5 h-3.5" />
                    <span>+ FlixGrab / Descargar</span>
                  </>
                )}
              </button>
            </div>
          </div>
        </div>
      )}


      {/* Modal Rápido de Configuración de Ingesta Avanzada */}
      {confirmItem && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/80 backdrop-blur-sm animate-in fade-in duration-150">
          <div className="bg-[#181818] border border-zinc-800 rounded-2xl p-6 max-w-lg w-full shadow-2xl space-y-5 animate-in zoom-in-95 duration-150">
            {/* Cabecera del modal */}
            <div className="flex items-start justify-between gap-3 pb-3 border-b border-zinc-800">
              <div className="flex items-center gap-2.5">
                <div className="p-2 bg-red-600/20 text-red-500 rounded-xl border border-red-500/30">
                  <DownloadCloud className="w-5 h-5" />
                </div>
                <div>
                  <h3 className="font-bold text-base text-white">
                    Confirmar Descarga hacia el Servidor
                  </h3>
                  <p className="text-xs text-zinc-400">
                    Se encolará la ingesta On-Net con indexación automática en catálogo.
                  </p>
                </div>
              </div>
              <button
                type="button"
                onClick={() => setConfirmItem(null)}
                className="text-zinc-400 hover:text-white p-1 rounded-lg transition-colors cursor-pointer"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            {/* Vista previa del título */}
            <div className="flex gap-4 p-3.5 rounded-xl bg-zinc-950/70 border border-zinc-800/80">
              <img
                src={confirmItem.poster_url || `/api/media/poster?title=${encodeURIComponent(confirmItem.title)}`}
                alt={confirmItem.title}
                className="w-16 h-24 object-cover rounded-lg border border-zinc-700/60 shadow shrink-0"
                onError={(e) => {
                  e.target.onerror = null;
                  e.target.src = `/api/media/poster?title=${encodeURIComponent(confirmItem.title)}`;
                }}
              />
              <div className="flex-1 min-w-0 space-y-1">
                <div className="flex items-center gap-2">
                  <PlatformMiniBadge provider={confirmItem.assignedProvider || confirmItem.provider} />
                  <span className="text-[10px] text-zinc-400 font-mono">
                    {confirmItem.media_type === 'series' ? 'Serie' : 'Película'} • {confirmItem.year || '2024'}
                  </span>
                </div>
                <h4 className="font-bold text-sm text-white truncate">{confirmItem.title}</h4>
                <p className="text-xs text-zinc-400 line-clamp-2 leading-relaxed">
                  {confirmItem.overview || 'Sin descripción disponible.'}
                </p>
              </div>
            </div>

            {/* Selección de Calidad de Ingesta */}
            <div className="space-y-1.5">
              <label className="block text-xs font-semibold text-zinc-300">
                Perfil de Calidad de Descarga:
              </label>
              <div className="grid grid-cols-3 gap-2">
                {['1080p', '4K HDR', '720p'].map((q) => (
                  <button
                    key={q}
                    type="button"
                    onClick={() => setDownloadQuality(q)}
                    className={`py-2 px-3 rounded-xl text-xs font-bold border transition-all cursor-pointer ${
                      downloadQuality === q
                        ? 'bg-red-600/20 border-red-500 text-red-300 shadow-sm'
                        : 'bg-zinc-900 border-zinc-800 text-zinc-400 hover:text-white'
                    }`}
                  >
                    {q}
                  </button>
                ))}
              </div>
            </div>

            {/* Carpeta destino */}
            <div className="space-y-1.5">
              <div className="flex items-center justify-between">
                <label className="block text-xs font-semibold text-zinc-300">
                  Carpeta Destino en Servidor:
                </label>
                <button
                  type="button"
                  onClick={() => setFolderPickerOpen(true)}
                  className="text-xs text-red-400 hover:text-red-300 flex items-center gap-1 cursor-pointer"
                >
                  <Folder className="w-3.5 h-3.5" />
                  <span>Examinar...</span>
                </button>
              </div>
              <div className="relative">
                <input
                  type="text"
                  value={targetFolder}
                  onChange={(e) => setTargetFolder(e.target.value)}
                  className="w-full px-3.5 py-2 bg-[#141414] border border-zinc-800 rounded-xl text-xs font-mono text-zinc-200 focus:outline-none focus:border-red-500/60"
                />
              </div>
              <p className="text-[11px] text-zinc-400">
                Almacenamiento local:{' '}
                <span className="text-emerald-400 font-mono font-bold">
                  /storage/media/{confirmItem?.assignedProvider || 'netflix'}
                </span>
              </p>
            </div>

            {/* Botones de acción */}
            <div className="flex items-center justify-end gap-3 pt-3 border-t border-zinc-800">
              <button
                type="button"
                onClick={() => setConfirmItem(null)}
                disabled={submittingDownload}
                className="px-4 py-2 text-xs font-semibold text-zinc-400 hover:text-white transition-colors cursor-pointer"
              >
                Cancelar
              </button>
              <button
                type="button"
                onClick={handleConfirmDownload}
                disabled={submittingDownload}
                className="flex items-center gap-2 px-5 py-2.5 bg-gradient-to-r from-red-600 to-red-700 hover:from-red-500 hover:to-red-600 text-white text-xs font-bold rounded-xl shadow-lg shadow-red-950/40 transition-all active:scale-95 disabled:opacity-50 cursor-pointer"
              >
                {submittingDownload ? (
                  <RefreshCw className="w-4 h-4 animate-spin text-white" />
                ) : (
                  <DownloadCloud className="w-4 h-4 text-white" />
                )}
                <span>{submittingDownload ? 'Programando...' : 'Iniciar Descarga Ahora'}</span>
              </button>
            </div>
          </div>
        </div>
      )}

      {/* Explorador de directorios */}
      <FolderPickerModal
        isOpen={folderPickerOpen}
        onClose={() => setFolderPickerOpen(false)}
        initialPath={targetFolder}
        onSelect={(path) => {
          const assigned = confirmItem?.assignedProvider || 'netflix';
          const resolved = path && path.includes(`/media/${assigned}`)
            ? path
            : `/storage/media/${assigned}`;
          setTargetFolder(resolved);
          setFolderPickerOpen(false);
        }}
        title="Seleccionar Carpeta Destino para Ingesta"
      />
    </div>
  );
}





(() => {
  'use strict';

  if (!window.ERCHub) return;

  const requests = new Map();
  let instanceNumber = 0;
  const documentFrameWidth = 760;
  const documentFrameHeight = 340;

  function element(tag, className = '', text = '') {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text) node.textContent = text;
    return node;
  }

  function safeWebUrl(raw) {
    try {
      const url = new URL(/^www\./i.test(raw) ? `https://${raw}` : raw);
      return ['http:', 'https:'].includes(url.protocol) ? url.href : null;
    } catch {
      return null;
    }
  }

  // One media recogniser/renderer is shared by Notice Board links, private
  // message links, and private-message attachments. Never build an iframe URL
  // from an arbitrary host; only these known providers have embed endpoints.
  function mediaDescriptor(raw) {
    const href = safeWebUrl(raw || '');
    if (!href) return null;
    const url = new URL(href);
    const host = url.hostname.toLowerCase().replace(/^www\./, '');
    if (url.protocol !== 'https:' && url.origin !== window.location.origin) return null;
    const extension = url.pathname.match(/\.([a-z0-9]+)$/i)?.[1]?.toLowerCase() || '';
    if (['mp3', 'm4a', 'ogg', 'wav', 'aac'].includes(extension)) return { kind: 'audio', src: href, label: 'Audio' };
    if (['mp4', 'webm', 'ogv'].includes(extension)) return { kind: 'video', src: href, label: 'Video' };

    let id = '';
    if (host === 'youtu.be') id = url.pathname.split('/')[1] || '';
    else if (['youtube.com', 'm.youtube.com', 'music.youtube.com'].includes(host)) {
      id = url.pathname === '/watch' ? (url.searchParams.get('v') || '')
        : (url.pathname.match(/^\/(?:shorts|live|embed)\/([^/]+)/)?.[1] || '');
    }
    if (/^[A-Za-z0-9_-]{11}$/.test(id)) {
      return { kind: 'iframe-video', src: `https://www.youtube-nocookie.com/embed/${id}`, label: 'YouTube video' };
    }
    if (['vimeo.com', 'player.vimeo.com'].includes(host)) {
      const videoId = url.pathname.match(/^(?:\/video)?\/(\d+)(?:\/|$)/)?.[1];
      if (videoId) {
        const hash = url.searchParams.get('h');
        const suffix = hash && /^[a-f0-9]{6,64}$/i.test(hash) ? `?h=${hash}` : '';
        return { kind: 'iframe-video', src: `https://player.vimeo.com/video/${videoId}${suffix}`, label: 'Vimeo video' };
      }
    }
    if (host === 'open.spotify.com') {
      const path = url.pathname.replace(/^\/intl-[a-z-]+(?=\/)/i, '');
      const match = path.match(/^\/(track|episode|show|album|playlist)\/([A-Za-z0-9]{22})(?:\/|$)/);
      if (match) return { kind: 'iframe-audio', src: `https://open.spotify.com/embed/${match[1]}/${match[2]}`, label: 'Spotify audio' };
    }
    if (host === 'soundcloud.com' && /^\/[A-Za-z0-9_-]+\/[A-Za-z0-9_-]+/.test(url.pathname)) {
      return { kind: 'iframe-audio', src: `https://w.soundcloud.com/player/?url=${encodeURIComponent(href)}&auto_play=false`, label: 'SoundCloud audio' };
    }
    return null;
  }

  function createMediaEmbed(descriptor, { label = '', sourceUrl = '' } = {}) {
    if (!descriptor || !['audio', 'video', 'iframe-audio', 'iframe-video'].includes(descriptor.kind)) return null;
    const wrapper = element('div', `hub-media-embed is-${descriptor.kind}`);
    const title = label || descriptor.label || 'Media';
    let player;
    if (descriptor.kind === 'audio' || descriptor.kind === 'video') {
      player = element(descriptor.kind);
      player.controls = true;
      player.preload = 'none';
      player.setAttribute('aria-label', `Play ${title}`);
      if (descriptor.kind === 'video') player.setAttribute('playsinline', '');
    } else {
      player = element('iframe');
      player.title = `Play ${title}`;
      player.loading = 'lazy';
      player.referrerPolicy = 'strict-origin-when-cross-origin';
      player.setAttribute('sandbox', 'allow-scripts allow-same-origin allow-popups allow-presentation');
      player.setAttribute('allow', 'autoplay; encrypted-media; fullscreen; picture-in-picture');
      player.setAttribute('allowfullscreen', '');
    }
    player.src = descriptor.src;
    wrapper.append(player);
    if (sourceUrl) {
      const source = element('a', 'hub-media-embed-link', title);
      source.href = sourceUrl;
      source.target = '_blank';
      source.rel = 'noopener noreferrer';
      wrapper.append(source);
    }
    return wrapper;
  }

  function linkifyFragment(value, className = '') {
    const text = String(value || '');
    const fragment = document.createDocumentFragment();
    const expression = /(?:https?:\/\/|www\.)[^\s<>]+/gi;
    let cursor = 0;
    let match;
    while ((match = expression.exec(text)) !== null) {
      let display = match[0];
      while (/[.,;:!?\])}]/.test(display.slice(-1))) display = display.slice(0, -1);
      fragment.append(document.createTextNode(text.slice(cursor, match.index)));
      const href = display && safeWebUrl(display);
      if (href) {
        const link = element('a', className, display);
        link.href = href;
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        fragment.append(link);
      } else if (display) {
        fragment.append(document.createTextNode(display));
      }
      fragment.append(document.createTextNode(match[0].slice(display.length)));
      cursor = match.index + match[0].length;
    }
    fragment.append(document.createTextNode(text.slice(cursor)));
    return fragment;
  }

  function linkifyPlainText(container, value, className = '') {
    container.replaceChildren(linkifyFragment(value, className));
  }

  function linkifyRichSurface(surface, className = '') {
    const walker = document.createTreeWalker(surface, NodeFilter.SHOW_TEXT, {
      acceptNode(node) {
        if (!node.nodeValue || !/(?:https?:\/\/|www\.)/i.test(node.nodeValue)) return NodeFilter.FILTER_REJECT;
        if (node.parentElement?.closest('a,script,style')) return NodeFilter.FILTER_REJECT;
        return NodeFilter.FILTER_ACCEPT;
      },
    });
    const nodes = [];
    while (walker.nextNode()) nodes.push(walker.currentNode);
    nodes.forEach((node) => node.replaceWith(linkifyFragment(node.nodeValue, className)));
  }

  function styleBrowserDocument(frame) {
    // Same-origin preview requests load directly in the viewer's browser.
    // Scripts are disabled by the iframe sandbox; the parent only trims the
    // page's chrome and scrollbars after the authenticated page has loaded.
    const document = frame.contentDocument;
    if (!document?.querySelector('.app-shell')) return false;
    const previewStyle = document.createElement('style');
    previewStyle.textContent = `
      html, body { width: ${documentFrameWidth}px !important; min-width: 0 !important; height: ${documentFrameHeight}px !important; overflow: hidden !important; background: #f3f6f8 !important; }
      html, body, * { scrollbar-width: none !important; }
      *::-webkit-scrollbar { display: none !important; }
      .app-shell { display: block !important; width: ${documentFrameWidth}px !important; min-height: ${documentFrameHeight}px !important; }
      .sidebar, .topbar, .print-brand-header, .toast-stack, .overlay-dialog { display: none !important; }
      .main-area { display: block !important; width: ${documentFrameWidth}px !important; min-width: 0 !important; }
      .page-content { width: ${documentFrameWidth}px !important; min-width: 0 !important; padding: 18px 22px 0 !important; overflow: hidden !important; }
      .page-content.admin-page > :not([data-admin-panel]) { display: none !important; }
      .page-content.admin-page > [data-admin-panel][hidden] { display: none !important; }
      .page-content.admin-page > [data-admin-panel]:not([hidden]) { display: block !important; }
      .admin-table-panel, .table-scroll { overflow: hidden !important; }
    `;
    document.head.append(previewStyle);
    return true;
  }

  function visualFrame(media) {
    const frame = element('iframe', 'link-preview-frame');
    frame.setAttribute('sandbox', 'allow-same-origin');
    frame.setAttribute('aria-hidden', 'true');
    frame.referrerPolicy = 'no-referrer';
    frame.tabIndex = -1;
    frame.hidden = true;
    media.append(frame);
    return frame;
  }

  function browserFrameUrl(raw) {
    const href = safeWebUrl(raw || '');
    if (!href) return null;
    const target = new URL(href);
    if (target.origin === window.location.origin) {
      target.searchParams.set('link_preview', '1');
      return target.href;
    }
    if (target.protocol !== 'https:') return null;
    // Google Slides' editing route is not its embeddable viewer. The viewer
    // still loads in this person's browser, with whatever access they have.
    if (target.hostname === 'docs.google.com'
      && /^\/presentation\/d\/[^/]+\/(?:edit|view|preview)(?:\/.*)?$/.test(target.pathname)) {
      target.pathname = target.pathname.replace(/\/(?:edit|view|preview)(?:\/.*)?$/, '/preview');
    }
    return target.href;
  }

  function canShowBrowserFrame(url, data) {
    const href = browserFrameUrl(url);
    return Boolean(href && !(data?.frame_blocked && href === url));
  }

  function showBrowserFrame(frame, media, url, data, isCurrent, loaded, unavailable) {
    const href = browserFrameUrl(url);
    // The metadata-only fallback can identify an explicit X-Frame-Options or
    // frame-ancestors refusal. Do not reveal the browser's broken-frame page.
    // A transformed embed URL (such as Google Slides /preview) may differ from
    // the fetched page and must still be allowed to load.
    if (!canShowBrowserFrame(url, data)) {
      unavailable();
      return;
    }
    const sameOrigin = new URL(href).origin === window.location.origin;
    if (sameOrigin) {
      const scale = Math.min(media.clientWidth / documentFrameWidth, media.clientHeight / documentFrameHeight);
      frame.classList.add('is-document');
      media.classList.add('has-document-frame');
      frame.style.transform = `scale(${scale})`;
      frame.style.left = `${Math.round((media.clientWidth - documentFrameWidth * scale) / 2)}px`;
      frame.style.top = `${Math.round((media.clientHeight - documentFrameHeight * scale) / 2)}px`;
    } else {
      frame.style.transform = `scale(${media.clientWidth / 1280})`;
      frame.style.left = '0px';
      frame.style.top = '0px';
    }
    frame.setAttribute('sandbox', sameOrigin ? 'allow-same-origin' : 'allow-scripts allow-same-origin');
    frame.onload = () => {
      if (!frame.isConnected || !isCurrent()) return;
      if (sameOrigin) {
        try {
          if (!styleBrowserDocument(frame)) { unavailable(); return; }
        } catch { unavailable(); return; }
      }
      loaded();
    };
    frame.onerror = () => { if (isCurrent()) unavailable(); };
    frame.hidden = false;
    frame.src = href;
  }

  function resetVisualFrame(frame) {
    frame.onload = null;
    frame.onerror = null;
    frame.hidden = true;
    frame.classList.remove('is-document');
    frame.parentElement?.classList.remove('has-document-frame');
    frame.removeAttribute('src');
    frame.setAttribute('sandbox', 'allow-same-origin');
  }

  async function publicMetadata(url) {
    const controller = new AbortController();
    const timeout = window.setTimeout(() => controller.abort(), 8000);
    try {
      const response = await fetch(`/api/link-previews?url=${encodeURIComponent(url)}`, {
        credentials: 'same-origin',
        cache: 'no-store',
        signal: controller.signal,
      });
      if (!response.ok) return null;
      const payload = await response.json();
      return payload?.ok && payload.data?.url === url ? payload.data : null;
    } catch {
      return null;
    } finally {
      window.clearTimeout(timeout);
    }
  }

  async function resolvedPreview(url) {
    const browser = await browserPreview(url);
    const target = new URL(url);
    const frameUrl = browserFrameUrl(url);
    if (target.origin === window.location.origin || browser?.image_url
      || (frameUrl !== url && frameUrl?.startsWith('https://docs.google.com/presentation/d/'))) return browser;
    const fallback = await publicMetadata(url);
    if (!fallback) return browser;
    if (browser?.status === 'ready') {
      return {
        ...browser,
        image_url: fallback.image_url || browser.image_url,
        favicon_url: browser.favicon_url || fallback.favicon_url,
        frame_blocked: fallback.frame_blocked,
      };
    }
    return { ...fallback, source: 'public-metadata' };
  }

  async function browserPreview(url) {
    const target = new URL(url);
    const controller = new AbortController();
    const timeout = window.setTimeout(() => controller.abort(), 4000);
    try {
      const response = await fetch(target.href, {
        method: 'GET',
        credentials: 'include',
        mode: 'cors',
        cache: 'no-store',
        redirect: 'follow',
        referrerPolicy: 'no-referrer',
        headers: { Accept: 'text/html' },
        signal: controller.signal,
      });
      const resolved = new URL(response.url);
      if (!['http:', 'https:'].includes(resolved.protocol)) {
        return { url, resolved_url: url, status: 'unavailable', source: 'browser' };
      }
      const contentType = response.headers.get('content-type') || '';
      if (/^image\/(?:png|jpe?g|webp|gif|avif)/i.test(contentType)) {
        return {
          url, resolved_url: resolved.href, title: resolved.pathname.split('/').pop() || resolved.hostname,
          description: resolved.href, site_name: resolved.hostname, host: resolved.hostname,
          image_url: resolved.href, favicon_url: null, status: 'ready', source: 'browser',
        };
      }
      if (!/text\/html|application\/xhtml\+xml/i.test(contentType)) {
        return { url, resolved_url: resolved.href, status: 'unavailable', source: 'browser' };
      }

      // Metadata is normally in the first part of an HTML response. Cap work
      // done for large third-party pages; nothing is persisted on the server.
      const reader = response.body?.getReader();
      let html = '';
      if (reader) {
        const decoder = new TextDecoder();
        let remaining = 750000;
        while (remaining > 0) {
          const { done, value } = await reader.read();
          if (done) break;
          const chunk = value.subarray(0, remaining);
          html += decoder.decode(chunk, { stream: true });
          remaining -= chunk.length;
          if (chunk.length < value.length) break;
        }
        await reader.cancel().catch(() => {});
        html += decoder.decode();
      } else {
        html = (await response.text()).slice(0, 750000);
      }
      const document = new DOMParser().parseFromString(html, 'text/html');

      const meta = (key) => document.querySelector(`meta[property="${key}"], meta[name="${key}"]`)?.getAttribute('content')?.trim() || '';
      const sameOrigin = resolved.origin === window.location.origin;
      const section = sameOrigin ? document.querySelector('[data-admin-panel]:not([hidden]) .admin-section-head h3') : null;
      const heading = sameOrigin
        ? (section?.textContent?.trim() || document.querySelector('main .page-intro h2, main h1')?.textContent?.trim() || '')
        : '';
      const title = heading || meta('og:title') || document.title.trim() || resolved.hostname;
      const sectionDescription = section?.parentElement?.querySelector('p')?.textContent?.trim() || '';
      const description = sectionDescription || meta('og:description') || meta('description') || resolved.href;
      const resolveAsset = (value) => {
        if (!value) return null;
        try {
          const asset = new URL(value, resolved.href);
          return asset.protocol === 'https:' || asset.origin === window.location.origin ? asset.href : null;
        } catch { return null; }
      };
      return {
        url,
        resolved_url: resolved.href,
        title: title.slice(0, 500),
        description: description.slice(0, 1000),
        site_name: (meta('og:site_name') || resolved.hostname).slice(0, 255),
        host: resolved.hostname,
        image_url: resolveAsset(meta('og:image:secure_url') || meta('og:image') || meta('twitter:image')),
        favicon_url: resolveAsset(document.querySelector('link[rel~="icon"]')?.getAttribute('href'))
          || resolveAsset(`${resolved.origin}/favicon.ico`),
        status: 'ready',
        source: 'browser',
      };
    } catch {
      return { url, resolved_url: url, status: 'unavailable', source: 'browser' };
    } finally {
      window.clearTimeout(timeout);
    }
  }

  function previewData(url) {
    const existing = requests.get(url);
    if (existing && existing.expiresAt > Date.now()) return existing.promise;
    const entry = { expiresAt: Date.now() + 10000, promise: null };
    entry.promise = resolvedPreview(url).then((data) => {
      entry.expiresAt = Date.now() + (data?.status === 'ready' ? 60000 : 10000);
      return data;
    }).catch(() => {
      requests.delete(url);
      return null;
    });
    requests.set(url, entry);
    return entry.promise;
  }

  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState !== 'visible') return;
    requests.clear();
    document.querySelectorAll('.link-inline-preview').forEach((card) => {
      if (card.isConnected) card.loadLinkPreview?.();
    });
  });

  function imageSources(data) {
    if (!data) return [];
    const image = data.status === 'ready' ? safeWebUrl(data.image_url || '') : null;
    return image ? [{ url: image }] : [];
  }

  function imageSource(data) {
    return imageSources(data)[0]?.url || null;
  }

  function loadPreviewImage(image, data, isCurrent, loaded, unavailable) {
    const sources = imageSources(data);
    let index = 0;
    let stopped = false;
    const active = () => !stopped && isCurrent();
    const attempt = () => {
      if (!active()) return;
      const source = sources[index];
      if (!source) {
        unavailable();
        return;
      }
      image.onload = () => { if (active()) loaded(); };
      image.onerror = () => {
        if (!active()) return;
        index++;
        attempt();
      };
      image.src = source.url;
    };
    attempt();
    return () => {
      stopped = true;
      image.onload = null;
      image.onerror = null;
      image.removeAttribute('src');
    };
  }

  function faviconSource(data, pageUrl) {
    const icon = safeWebUrl(data?.favicon_url || '');
    if (icon) return icon;
    const page = safeWebUrl(pageUrl || '');
    return page ? `${new URL(page).origin}/favicon.ico` : null;
  }

  function unavailableDescription() {
    return 'Open the link to view the page.';
  }

  function create({ warm = false, hover = true } = {}) {
    const bound = new WeakSet();
    const warmers = new Map();
    const inlineObserver = 'IntersectionObserver' in window
      ? new IntersectionObserver((entries) => {
        entries.forEach((entry) => {
          if (!entry.isIntersecting) return;
          inlineObserver.unobserve(entry.target);
          entry.target.loadLinkPreview?.();
        });
      }, { rootMargin: '250px 0px' })
      : null;

    function inline(container, link) {
      const url = safeWebUrl(link?.href);
      if (!url) return;
      const playable = mediaDescriptor(url);
      if (playable) {
        container.append(createMediaEmbed(playable, { sourceUrl: url }));
        return;
      }
      const hostname = new URL(url).hostname.replace(/^www\./, '');
      const card = element('a', 'link-inline-preview loading');
      card.href = url;
      card.target = '_blank';
      card.rel = 'noopener noreferrer';
      card.setAttribute('aria-label', `Preview and open ${hostname}`);
      const cardMedia = element('span', 'link-inline-preview-media');
      const cardImage = element('img');
      cardImage.alt = '';
      cardImage.decoding = 'async';
      cardImage.referrerPolicy = 'no-referrer';
      cardMedia.append(cardImage);
      const cardFrame = visualFrame(cardMedia);
      const cardCopy = element('span', 'link-inline-preview-copy');
      const cardIdentity = element('span', 'link-inline-preview-identity');
      const cardMark = element('span', 'link-inline-preview-mark');
      const cardInitial = element('span', 'link-inline-preview-mark-fallback', hostname.charAt(0).toUpperCase());
      const cardFavicon = element('img');
      cardFavicon.alt = '';
      cardFavicon.decoding = 'async';
      cardFavicon.referrerPolicy = 'no-referrer';
      cardFavicon.hidden = true;
      cardMark.append(cardInitial, cardFavicon);
      const cardSite = element('strong', '', hostname);
      cardIdentity.append(cardMark, cardSite);
      const cardTitle = element('strong', 'link-inline-preview-title', hostname);
      const cardDescription = element('small', 'link-inline-preview-description', url);
      cardCopy.append(cardIdentity, cardTitle, cardDescription);
      card.append(cardMedia, cardCopy);
      container.append(card);
      let loadSequence = 0;
      let cancelImageLoad = null;

      card.loadLinkPreview = () => {
        const currentSequence = ++loadSequence;
        cancelImageLoad?.();
        cancelImageLoad = null;
        card.classList.add('loading');
        card.classList.remove('has-image', 'no-image');
        resetVisualFrame(cardFrame);
        previewData(url).then((data) => {
          if (!card.isConnected || currentSequence !== loadSequence) return;
          const resolved = safeWebUrl(data?.resolved_url || data?.url || '') || url;
          const siteName = String(data?.site_name || data?.host || hostname);
          card.href = url;
          cardSite.textContent = siteName;
          cardTitle.textContent = data?.status === 'ready' ? (data.title || hostname) : hostname;
          cardDescription.textContent = data?.status === 'ready'
            ? (data.description || resolved)
            : unavailableDescription();
          cardInitial.textContent = (siteName.trim().charAt(0) || hostname.charAt(0)).toUpperCase();
          const faviconUrl = faviconSource(data, url);
          if (faviconUrl) {
            cardFavicon.onload = () => {
              if (!card.isConnected) return;
              cardFavicon.hidden = false;
              cardInitial.hidden = true;
              card.classList.add('has-favicon');
            };
            cardFavicon.onerror = () => {
              cardFavicon.hidden = true;
              cardInitial.hidden = false;
              card.classList.remove('has-favicon');
            };
            cardFavicon.src = faviconUrl;
          }
          if (!data) {
            card.classList.remove('loading');
            card.classList.add('no-image');
            return;
          }
          const loadImage = () => {
            if (!card.isConnected || currentSequence !== loadSequence) return;
            const sources = imageSources(data);
            const showFrameFallback = () => {
              card.classList.add('loading');
              showBrowserFrame(cardFrame, cardMedia, url, data,
                () => card.isConnected && currentSequence === loadSequence,
                () => {
                  card.classList.remove('loading', 'no-image');
                  card.classList.add('has-image');
                },
                () => {
                  card.classList.remove('loading', 'has-image');
                  card.classList.add('no-image');
                });
            };
            if (sources.length === 0) {
              showFrameFallback();
              return;
            }
            cancelImageLoad = loadPreviewImage(cardImage, data, () => card.isConnected && currentSequence === loadSequence, () => {
              card.classList.remove('loading', 'no-image');
              card.classList.add('has-image');
            }, showFrameFallback);
          };
          loadImage();
        });
      };
      if (inlineObserver) inlineObserver.observe(card);
      else card.loadLinkPreview();
    }

    if (!hover) return { inline, bind() {}, close() {} };

    const preview = element('aside', 'notice-hover-preview');
    preview.id = `hub-link-hover-preview-${++instanceNumber}`;
    preview.hidden = true;
    preview.setAttribute('role', 'dialog');
    preview.setAttribute('aria-label', 'Link preview');
    const card = element('a', 'notice-hover-preview-card');
    card.target = '_blank';
    card.rel = 'noopener noreferrer';
    const header = element('span', 'notice-hover-preview-header');
    const mark = element('span', 'notice-hover-preview-mark');
    const initial = element('span', 'notice-hover-preview-mark-fallback', '↗');
    const favicon = element('img');
    favicon.alt = '';
    favicon.decoding = 'async';
    favicon.referrerPolicy = 'no-referrer';
    favicon.hidden = true;
    mark.append(initial, favicon);
    const identity = element('span', 'notice-hover-preview-identity');
    const site = element('strong', '', 'Web link');
    const host = element('small');
    identity.append(site, host);
    header.append(mark, identity, element('span', 'notice-hover-preview-launch', '↗'));
    const media = element('span', 'notice-hover-preview-media');
    const image = element('img');
    image.alt = '';
    image.decoding = 'async';
    image.referrerPolicy = 'no-referrer';
    media.append(image);
    const frame = visualFrame(media);
    const copy = element('span', 'notice-hover-preview-copy');
    const title = element('strong', '', 'Open link');
    const description = element('span');
    copy.append(title, description);
    const footer = element('span', 'notice-hover-preview-footer');
    footer.append(element('span', '', 'Page preview'), element('strong', '', 'Open page  ↗'));
    card.append(header, media, copy, footer);
    preview.append(card);
    document.body.append(preview);

    let activeLink = null;
    let sequence = 0;
    let showTimer = 0;
    let hideTimer = 0;
    let finishTimer = 0;
    let suppressFocus = false;
    let cancelHoverImageLoad = null;

    function clearTimers() {
      window.clearTimeout(showTimer);
      window.clearTimeout(hideTimer);
      window.clearTimeout(finishTimer);
    }

    function position() {
      if (preview.hidden || !activeLink?.isConnected) return;
      const anchor = activeLink.getBoundingClientRect();
      const width = preview.offsetWidth;
      const height = preview.offsetHeight;
      const centre = anchor.left + anchor.width / 2;
      const left = Math.max(12, Math.min(centre - Math.min(width * .34, 145), window.innerWidth - width - 12));
      const below = anchor.bottom + 11;
      const above = below + height > window.innerHeight - 12 && anchor.top - height - 11 >= 12;
      const top = above ? anchor.top - height - 11 : Math.max(12, Math.min(below, window.innerHeight - height - 12));
      preview.classList.toggle('above', above);
      preview.style.left = `${Math.round(left)}px`;
      preview.style.top = `${Math.round(top)}px`;
      preview.style.setProperty('--notice-preview-arrow-left', `${Math.round(Math.max(22, Math.min(centre - left, width - 22)))}px`);
    }

    function fill(data, sourceUrl, loading, currentSequence) {
      let resolved = safeWebUrl(data?.resolved_url || data?.url || '') || sourceUrl;
      let hostname = '';
      try { hostname = new URL(resolved).hostname.replace(/^www\./, ''); } catch { hostname = 'Web link'; }
      const siteName = String(data?.site_name || data?.host || hostname);
      card.href = sourceUrl;
      site.textContent = siteName;
      host.textContent = hostname;
      title.textContent = data?.status === 'ready'
        ? (data.title || activeLink?.textContent.trim() || hostname)
        : hostname;
      description.textContent = data?.status === 'ready'
        ? (data.description || resolved)
        : unavailableDescription();
      initial.textContent = (siteName.trim().charAt(0) || '↗').toUpperCase();
      preview.classList.toggle('loading', loading);
      preview.classList.toggle('generic', !loading && data?.status !== 'ready');
      preview.classList.remove('has-image', 'no-image');
      cancelHoverImageLoad?.();
      cancelHoverImageLoad = null;
      image.onload = null;
      image.onerror = null;
      image.removeAttribute('src');
      resetVisualFrame(frame);
      favicon.onload = null;
      favicon.onerror = null;
      favicon.removeAttribute('src');
      favicon.hidden = true;
      initial.hidden = false;
      mark.classList.remove('has-favicon');
      if (loading) return;
      if (!data) {
        preview.classList.add('no-image');
        return;
      }
      const faviconUrl = faviconSource(data, sourceUrl);
      if (faviconUrl) {
        favicon.onload = () => {
          if (currentSequence !== sequence || preview.hidden) return;
          favicon.hidden = false;
          initial.hidden = true;
          mark.classList.add('has-favicon');
        };
        favicon.onerror = () => {
          favicon.hidden = true;
          initial.hidden = false;
          mark.classList.remove('has-favicon');
        };
        favicon.src = faviconUrl;
      }
      const loadImage = () => {
        if (currentSequence !== sequence || preview.hidden) return;
        const sources = imageSources(data);
        const showFrameFallback = () => {
          preview.classList.add('loading');
          showBrowserFrame(frame, media, sourceUrl, data,
            () => currentSequence === sequence && !preview.hidden,
            () => {
              preview.classList.remove('loading', 'no-image');
              preview.classList.add('has-image');
              position();
            },
            () => {
              preview.classList.remove('loading', 'has-image');
              preview.classList.add('no-image');
              position();
            });
        };
        if (sources.length === 0) {
          showFrameFallback();
          return;
        }
        preview.classList.add('loading');
        preview.classList.remove('has-image', 'no-image');
        cancelHoverImageLoad = loadPreviewImage(image, data, () => currentSequence === sequence && !preview.hidden, () => {
          preview.classList.remove('loading', 'no-image');
          preview.classList.add('has-image');
          position();
        }, showFrameFallback);
      };
      loadImage();
    }

    function close(immediate = false) {
      clearTimers();
      if (preview.hidden) return;
      cancelHoverImageLoad?.();
      cancelHoverImageLoad = null;
      preview.classList.remove('is-visible');
      const currentSequence = ++sequence;
      if (immediate) {
        preview.hidden = true;
        activeLink = null;
      } else {
        finishTimer = window.setTimeout(() => {
          if (currentSequence !== sequence || preview.classList.contains('is-visible')) return;
          preview.hidden = true;
          activeLink = null;
        }, 210);
      }
    }

    function open(link) {
      activeLink = link;
      const currentSequence = ++sequence;
      const url = link.href;
      fill(null, url, true, currentSequence);
      preview.hidden = false;
      preview.classList.remove('is-visible');
      position();
      window.requestAnimationFrame(() => {
        if (currentSequence !== sequence || preview.hidden) return;
        preview.classList.add('is-visible');
      });
      previewData(url).then((data) => {
        if (currentSequence !== sequence || activeLink !== link || preview.hidden) return;
        fill(data, url, false, currentSequence);
        position();
      });
    }

    function schedule(link, delay = 90) {
      clearTimers();
      if (activeLink === link && !preview.hidden) {
        preview.classList.add('is-visible');
        return;
      }
      showTimer = window.setTimeout(() => open(link), delay);
    }

    function scheduleClose() {
      window.clearTimeout(showTimer);
      window.clearTimeout(hideTimer);
      hideTimer = window.setTimeout(() => {
        if (preview.matches(':hover, :focus-within') || activeLink?.matches(':hover, :focus')) return;
        close();
      }, 145);
    }

    function warmLink(link) {
      const url = link?.href;
      if (!url || warmers.has(url)) return;
      previewData(url).then((data) => {
        if (!data || !link.isConnected) return;
        const source = imageSource(data);
        if (!source) return;
        const warmer = new Image();
        warmers.set(url, warmer);
        warmer.decoding = 'async';
        warmer.onerror = () => {
          warmers.delete(url);
        };
        warmer.src = source;
      });
    }

    const observer = warm && 'IntersectionObserver' in window
      ? new IntersectionObserver((entries) => {
        entries.forEach((entry) => {
          if (!entry.isIntersecting) return;
          observer.unobserve(entry.target);
          warmLink(entry.target);
        });
      }, { rootMargin: '180px 0px' })
      : null;

    function bind(link) {
      if (!safeWebUrl(link?.href) || bound.has(link)) return;
      bound.add(link);
      link.classList.add('notice-preview-link');
      link.target = '_blank';
      link.rel = 'noopener noreferrer';
      link.setAttribute('aria-describedby', preview.id);
      observer?.observe(link);
      link.addEventListener('mouseenter', () => {
        if (warm) warmLink(link);
        schedule(link);
      });
      link.addEventListener('mouseleave', scheduleClose);
      link.addEventListener('focus', () => {
        if (suppressFocus) {
          suppressFocus = false;
          return;
        }
        schedule(link, 0);
      });
      link.addEventListener('blur', () => {
        suppressFocus = false;
        scheduleClose();
      });
    }

    preview.addEventListener('mouseenter', () => window.clearTimeout(hideTimer));
    preview.addEventListener('mouseleave', scheduleClose);
    preview.addEventListener('focusin', () => window.clearTimeout(hideTimer));
    preview.addEventListener('focusout', scheduleClose);
    window.addEventListener('resize', position, { passive: true });
    window.addEventListener('scroll', position, { capture: true, passive: true });
    document.addEventListener('keydown', (event) => {
      if (event.key !== 'Escape' || preview.hidden) return;
      const returnLink = activeLink;
      const focusWasInPreview = preview.contains(document.activeElement);
      close(true);
      if (focusWasInPreview && returnLink?.isConnected) {
        suppressFocus = true;
        returnLink.focus({ preventScroll: true });
      }
    });

    return { bind, close, inline };
  }

  window.ERCHubLinkPreviews = Object.freeze({ create, linkifyPlainText, linkifyRichSurface, mediaDescriptor, createMediaEmbed });
})();

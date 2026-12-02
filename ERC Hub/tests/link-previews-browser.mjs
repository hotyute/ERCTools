import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../public/assets/link-previews.js', import.meta.url), 'utf8');

function previewHarness(fetchImpl) {
  const calls = [];
  const context = {
    AbortController,
    Date,
    DOMParser: class {
      parseFromString(html) {
        return {
          title: (html.match(/<title>(.*?)<\/title>/i) || [,''])[1],
          querySelector() { return null; },
        };
      }
    },
    TextDecoder,
    URL,
    document: { addEventListener() {} },
    fetch: async (url, options) => {
      calls.push({ url, options });
      return fetchImpl(url, options);
    },
    window: {
      ERCHub: {},
      location: { origin: 'https://erchub.co.uk' },
      setTimeout,
      clearTimeout,
    },
  };
  const instrumented = source.replace(
    'window.ERCHubLinkPreviews = Object.freeze',
    'window.__previewData = previewData; window.__imageSources = imageSources; window.__browserFrameUrl = browserFrameUrl; window.__canShowBrowserFrame = canShowBrowserFrame; window.ERCHubLinkPreviews = Object.freeze'
  );
  vm.runInNewContext(instrumented, context);
  return { previewData: context.window.__previewData, imageSources: context.window.__imageSources, browserFrameUrl: context.window.__browserFrameUrl, canShowBrowserFrame: context.window.__canShowBrowserFrame, mediaDescriptor: context.window.ERCHubLinkPreviews.mediaDescriptor, calls };
}

test('same-origin previews use the viewer browser session and a direct same-site frame', async () => {
  const { previewData, browserFrameUrl, calls } = previewHarness(async (url) => ({
    url,
    headers: { get: () => 'text/html; charset=utf-8' },
    body: null,
    text: async () => '<title>Leave balances · ERC Hub</title>',
  }));
  const result = await previewData('https://erchub.co.uk/admin?tab=balances');
  assert.equal(result.title, 'Leave balances · ERC Hub');
  assert.equal(result.source, 'browser');
  assert.equal(calls[0].options.credentials, 'include');
  assert.equal(calls[0].options.cache, 'no-store');
  assert.equal(result.visual_html, undefined);
  assert.equal(browserFrameUrl('https://erchub.co.uk/admin?tab=balances'), 'https://erchub.co.uk/admin?tab=balances&link_preview=1');
});

test('a blocked cross-origin fetch can use a known embeddable viewer without a public fetch', async () => {
  const { previewData, calls, browserFrameUrl } = previewHarness(async (url) => {
    if (url.startsWith('/api/')) throw new Error('Slides must not use public metadata');
    throw new TypeError('Blocked by CORS');
  });
  const result = await previewData('https://docs.google.com/presentation/d/example/edit');
  assert.equal(result.status, 'unavailable');
  assert.equal(result.source, 'browser');
  assert.equal(calls[0].options.credentials, 'include');
  assert.equal(calls[0].options.referrerPolicy, 'no-referrer');
  assert.equal(browserFrameUrl(result.url), 'https://docs.google.com/presentation/d/example/preview');
  assert.equal(calls.length, 1);
});

test('a returned sign-in page is presented as the actual browser response', async () => {
  const { previewData } = previewHarness(async () => ({
    url: 'https://accounts.example.com/signin',
    headers: { get: () => 'text/html' },
    body: null,
    text: async () => '<title>Sign in</title>',
  }));
  const result = await previewData('https://example.com/private');
  assert.equal(result.status, 'ready');
  assert.equal(result.title, 'Sign in');
  assert.equal(result.resolved_url, 'https://accounts.example.com/signin');
});

test('public metadata supplies a social image when the browser cannot read a site', async () => {
  const { previewData, browserFrameUrl, calls } = previewHarness(async (url) => {
    if (url.startsWith('/api/')) return {
      ok: true,
      json: async () => ({ ok: true, data: {
        url: 'https://example.com/private',
        resolved_url: 'https://example.com/private',
        title: 'Public page',
        image_url: 'https://example.com/cover.jpg',
        status: 'ready',
      } }),
    };
    throw new TypeError('Blocked by CORS');
  });
  const result = await previewData('https://example.com/private');
  assert.equal(result.status, 'ready');
  assert.equal(result.source, 'public-metadata');
  assert.equal(result.image_url, 'https://example.com/cover.jpg');
  assert.equal(calls.length, 2);
  assert.equal(calls[1].options.credentials, 'same-origin');
  assert.equal(browserFrameUrl(result.url), 'https://example.com/private');
});

test('a site that forbids framing does not reveal a broken browser frame', async () => {
  const { previewData, canShowBrowserFrame } = previewHarness(async (url) => {
    if (url.startsWith('/api/')) return {
      ok: true,
      json: async () => ({ ok: true, data: {
        url: 'https://www.msn.com/en-gb', title: 'MSN', status: 'ready', frame_blocked: true,
      } }),
    };
    throw new TypeError('Blocked by CORS');
  });
  const result = await previewData('https://www.msn.com/en-gb');
  assert.equal(canShowBrowserFrame(result.url, result), false);
  assert.equal(canShowBrowserFrame('https://docs.google.com/presentation/d/example/edit', result), true);
});

test('Google Slides edit links use the browser viewer without dropping a slide target', () => {
  const { browserFrameUrl } = previewHarness(async () => { throw new Error('Not used'); });
  assert.equal(
    browserFrameUrl('https://docs.google.com/presentation/d/example/edit?slide=id.p#slide=id.p'),
    'https://docs.google.com/presentation/d/example/preview?slide=id.p#slide=id.p'
  );
  assert.equal(browserFrameUrl('https://erchub.co.uk/admin?tab=balances'), 'https://erchub.co.uk/admin?tab=balances&link_preview=1');
});

test('a social image loads directly in the browser without a server proxy', () => {
  const { imageSources } = previewHarness(async () => { throw new Error('Not used'); });
  const sources = imageSources({
    url: 'https://example.com/article', status: 'ready', source: 'browser', image_url: 'https://example.com/cover.jpg',
  });
  assert.equal(sources.length, 1);
  assert.equal(sources[0].url, 'https://example.com/cover.jpg');
});

test('shared media links resolve to native players or trusted provider embeds', () => {
  const { mediaDescriptor } = previewHarness(async () => { throw new Error('Not used'); });
  assert.equal(mediaDescriptor('https://files.example.com/briefing.mp3?download=1').kind, 'audio');
  assert.equal(mediaDescriptor('https://files.example.com/clip.webm').kind, 'video');
  assert.equal(mediaDescriptor('https://youtu.be/dQw4w9WgXcQ').src, 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ');
  assert.equal(mediaDescriptor('https://vimeo.com/76979871').src, 'https://player.vimeo.com/video/76979871');
  assert.equal(mediaDescriptor('https://open.spotify.com/track/4uLU6hMCjMI75M1A2tKUQC').kind, 'iframe-audio');
  assert.equal(mediaDescriptor('https://soundcloud.com/example/recording').kind, 'iframe-audio');
  assert.equal(mediaDescriptor('https://youtube.com.evil.example/watch?v=dQw4w9WgXcQ'), null);
  assert.equal(mediaDescriptor('http://files.example.com/clip.mp4'), null);
});

(() => {
  'use strict';

  const page = document.querySelector('[data-monthly-summary]');
  if (!page) return;
  const map = page.querySelector('[data-map-plot]');
  const note = page.querySelector('[data-map-note]');
  const data = page.querySelector('[data-map-schools]');
  const printButton = page.querySelector('[data-print-report]');
  const callouts = window.ERCHubMapCallouts;
  // Preserve the original large report lettering without letting wrapped
  // school names run into its corner logo. Only presentation pages change;
  // the published schools, their order, report links and chart totals do not.
  const schoolRows = [...page.querySelectorAll('.monthly-school-row')];
  const schoolTemplate = page.querySelector('.monthly-school-list')?.cloneNode(true);
  schoolTemplate?.querySelector('.monthly-schools-rows').replaceChildren();
  let schoolPageSignature = [...page.querySelectorAll('.monthly-school-list')]
    .map(sheet => sheet.querySelectorAll('.monthly-school-row').length).join(',');
  function paginateSchoolLists() {
    const first = page.querySelector('.monthly-school-list');
    if (!first || !schoolRows.length) return;
    // Measure the same template at its original, fixed reference width. This
    // avoids stale container-query sizes during a mobile -> print media switch
    // and shares the real type/layout rules instead of estimating name lengths.
    const measure = schoolTemplate.cloneNode(true);
    measure.removeAttribute('id');
    measure.querySelectorAll('[id]').forEach(element => element.removeAttribute('id'));
    measure.setAttribute('aria-hidden', 'true'); measure.inert = true;
    measure.style.cssText = 'position:fixed;left:-100000px;top:0;width:1055px!important;max-width:none!important;min-height:0!important;height:auto!important;aspect-ratio:auto;border:0!important;visibility:hidden;pointer-events:none';
    const measuredRows = schoolRows.map(row => row.cloneNode(true));
    measure.querySelector('.monthly-schools-rows').append(...measuredRows);
    page.append(measure);
    let available, heights;
    try {
      const listTop = measure.querySelector('.monthly-schools-rows').getBoundingClientRect().top - measure.getBoundingClientRect().top;
      // Reserve the original corner logo, its bottom inset and another caption
      // line for "Page n of n" on longer lists, plus a clear gap above the logo.
      available = 1491 - listTop - 166 * 227 / 315 - 58 - 57;
      heights = measuredRows.map(row => row.getBoundingClientRect().height);
    } finally { measure.remove(); }
    if (available <= 0) return;
    const groups = [[]];
    let used = 0;
    for (const [index, row] of schoolRows.entries()) {
      const height = heights[index];
      let group = groups[groups.length - 1];
      if (group.length && (used + height > available || group.length >= 15)) {
        group = []; groups.push(group); used = 0;
      }
      group.push(row); used += height;
    }
    const signature = groups.map(group => group.length).join(',');
    if (signature === schoolPageSignature) return;
    const oldSheets = [...page.querySelectorAll('.monthly-school-list')];
    const fragment = document.createDocumentFragment();
    groups.forEach((rows, index) => {
      const sheet = schoolTemplate.cloneNode(true);
      sheet.id = index ? `monthly-schools-${index + 1}` : 'monthly-schools';
      const heading = sheet.querySelector('h2');
      heading.id = `monthly-schools-title-${index}`;
      sheet.setAttribute('aria-labelledby', heading.id);
      sheet.querySelector('[data-school-page-label]').textContent = groups.length > 1 ? ` · Page ${index + 1} of ${groups.length}` : '';
      sheet.querySelector('.monthly-schools-rows').append(...rows);
      fragment.append(sheet);
    });
    first.before(fragment);
    oldSheets.forEach(sheet => sheet.remove());
    schoolPageSignature = signature;
  }
  const schoolLayoutReady = (document.fonts?.ready || Promise.resolve()).then(paginateSchoolLists);
  let schoolLayoutFrame = 0;
  if (window.ResizeObserver) new ResizeObserver(() => {
    cancelAnimationFrame(schoolLayoutFrame);
    schoolLayoutFrame = requestAnimationFrame(paginateSchoolLists);
  }).observe(page.querySelector('.monthly-sheets'));
  window.addEventListener('beforeprint', paginateSchoolLists);
  document.fonts?.addEventListener('loadingdone', paginateSchoolLists);
  const svgNS = 'http://www.w3.org/2000/svg';
  const postcodePattern = /\b(?:GIR\s?0AA|(?:[A-Z]{1,2}[0-9][A-Z0-9]?\s?[0-9][A-Z]{2}))\b/i;
  const bounds = { west: -11.3, east: 2.3, south: 49.1, north: 61.1 };
  const countryLabels = [['SCOTLAND', -4.0, 57.2], ['ENGLAND', -1.6, 53.1], ['WALES', -3.8, 52.2], ['IRELAND', -8.3, 53.3], ['N. IRELAND', -6.6, 54.7]];
  const width = 700;
  const height = 900;
  const radians = Math.PI / 180;
  const mercatorY = (latitude) => Math.log(Math.tan(Math.PI / 4 + latitude * radians / 2));
  const west = bounds.west * radians;
  const north = mercatorY(bounds.north);
  // A single, uniformly scaled projection keeps coastlines and markers aligned.
  // The previous independent longitude/latitude stretching distorted the land.
  const scale = Math.min((width - 64) / ((bounds.east - bounds.west) * radians), (height - 64) / (north - mercatorY(bounds.south)));
  const left = (width - (bounds.east * radians - west) * scale) / 2;
  const top = (height - (north - mercatorY(bounds.south)) * scale) / 2;

  function point(longitude, latitude) {
    return [
      left + (longitude * radians - west) * scale,
      top + (north - mercatorY(latitude)) * scale
    ];
  }

  function element(name, attributes = {}) {
    const node = document.createElementNS(svgNS, name);
    for (const [key, value] of Object.entries(attributes)) node.setAttribute(key, String(value));
    return node;
  }

  async function loadLand() {
    const response = await fetch(map.dataset.mapLandUrl, { credentials: 'omit', signal: AbortSignal.timeout(10000) });
    if (!response.ok) throw new Error('Map outline unavailable');
    const land = await response.json();
    if (land.type !== 'FeatureCollection' || !Array.isArray(land.features) || !land.features.length) throw new Error('Invalid map outline');
    return land;
  }

  function landPath(geometry) {
    const polygons = geometry.type === 'MultiPolygon' ? geometry.coordinates : [geometry.coordinates];
    return polygons.map(polygon => polygon.map(ring => 'M' + ring.map(([lon, lat]) => point(lon, lat).map(value => value.toFixed(1)).join(',')).join('L') + 'Z').join('')).join('');
  }

  function drawBase(svg, land, plan, prefix, captions) {
    const base = element('g', { 'data-map-base': '', 'aria-hidden': 'true' });
    const frame = plan.frame;
    const defs = element('defs');
    const sea = element('linearGradient', { id: `${prefix}-sea`, x2: '0%', y2: '100%' });
    sea.append(element('stop', { offset: '0%', 'stop-color': '#f5f9fc' }));
    sea.append(element('stop', { offset: '100%', 'stop-color': '#eaf2f8' }));
    defs.append(sea);
    const clip = element('clipPath', { id: `${prefix}-clip` });
    clip.append(element('rect', { width, height, rx: 18 }));
    defs.append(clip);
    const glow = element('radialGradient', { id: `${prefix}-glow` });
    glow.append(element('stop', { offset: '0%', 'stop-color': '#e8404b', 'stop-opacity': '.6' }));
    glow.append(element('stop', { offset: '55%', 'stop-color': '#ffae52', 'stop-opacity': '.3' }));
    glow.append(element('stop', { offset: '100%', 'stop-color': '#ffe18a', 'stop-opacity': '0' }));
    defs.append(glow);
    base.append(defs);
    base.append(element('rect', { ...frame, rx: 18, fill: `url(#${prefix}-sea)` }));
    const geography = element('g', { 'clip-path': `url(#${prefix}-clip)` });
    for (let latitude = 50; latitude <= 60; latitude += 2) {
      const [, y] = point(0, latitude);
      geography.append(element('line', { x1: 0, y1: y, x2: width, y2: y, stroke: '#dce7ef', 'stroke-width': .8 }));
    }
    for (let longitude = -10; longitude <= 2; longitude += 2) {
      const [x] = point(longitude, 0);
      geography.append(element('line', { x1: x, y1: 0, x2: x, y2: height, stroke: '#dce7ef', 'stroke-width': .8 }));
    }
    for (const feature of land.features) {
      const outline = element('path', { d: landPath(feature.geometry), fill: '#fff', stroke: '#8da7b9', 'stroke-width': 1.2, 'stroke-linejoin': 'round', 'fill-rule': 'evenodd', 'data-map-land': feature.properties.code });
      outline.append(element('title'));
      outline.lastChild.textContent = feature.properties.name;
      geography.append(outline);
    }
    for (const [label, lon, lat] of captions) {
      const [x, y] = point(lon, lat);
      const text = element('text', { x, y, 'text-anchor': 'middle', fill: '#70889b', 'font-family': 'Arial, Helvetica, sans-serif', 'font-size': 17, 'font-weight': 700, 'letter-spacing': 1.2 });
      text.textContent = label;
      geography.append(text);
    }
    base.append(geography);
    const compassX = plan.compass.x + plan.compass.width / 2;
    const northLabel = element('text', { x: compassX, y: plan.compass.y + 15, 'text-anchor': 'middle', fill: '#516b80', 'font-size': 17, 'font-weight': 700 });
    northLabel.textContent = 'N';
    base.append(northLabel);
    base.append(element('path', { d: `M${compassX} ${plan.compass.y + 59}V${plan.compass.y + 27}m-7 10 7-10 7 10`, fill: 'none', stroke: '#516b80', 'stroke-width': 2, 'stroke-linecap': 'round', 'stroke-linejoin': 'round' }));
    base.append(element('rect', { x: frame.x + .7, y: frame.y + .7, width: frame.width - 1.4, height: frame.height - 1.4, rx: 18, fill: 'none', stroke: '#d3e0e9', 'stroke-width': 1.4, 'data-map-frame': '' }));
    svg.append(base);
  }

  function setMessage(message) {
    map.replaceChildren();
    const placeholder = document.createElement('div');
    placeholder.className = 'monthly-map-placeholder';
    placeholder.textContent = message;
    map.append(placeholder);
  }

  function collectReports(schools) {
    const reports = new Map();
    for (const school of schools) {
      const reportId = Number(school.report_id);
      if (!Number.isSafeInteger(reportId) || reportId < 1) continue;
      if (!reports.has(reportId)) reports.set(reportId, { id: reportId, names: [], schools: [], postcodes: [], date: school.incident_date });
      const report = reports.get(reportId);
      if (school.name) report.names.push(String(school.name));
      const match = String(school.address || '').toUpperCase().match(postcodePattern);
      const postcode = match ? match[0].replace(/\s+/g, '') : '';
      if (postcode) report.postcodes.push(postcode);
      if (!report.schools.some(item => item.name === school.name && item.postcode === postcode)) {
        report.schools.push({name: String(school.name || `Report ${reportId}`), postcode, address: String(school.address || '')});
      }
    }
    return reports;
  }

  async function locatePostcodes(postcodes) {
    const positions = new Map();
    const list = [...new Set(postcodes)];
    for (let start = 0; start < list.length; start += 100) {
      const response = await fetch('https://api.postcodes.io/postcodes?filter=postcode,longitude,latitude,admin_district', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ postcodes: list.slice(start, start + 100) }),
        signal: AbortSignal.timeout(10000),
        credentials: 'omit',
        cache: 'no-store'
      });
      if (!response.ok) throw new Error('Postcode lookup unavailable');
      const result = await response.json();
      if (!Array.isArray(result.result)) throw new Error('Invalid postcode lookup');
      for (const entry of result.result) {
        if (!entry.result) continue;
        const longitude = entry.result.longitude === null ? NaN : Number(entry.result.longitude);
        const latitude = entry.result.latitude === null ? NaN : Number(entry.result.latitude);
        if (!Number.isFinite(longitude) || !Number.isFinite(latitude)) continue;
        const clean = value => typeof value === 'string' ? value.replace(/\s+/g, ' ').trim() : '';
        positions.set(String(entry.query).replace(/\s+/g, '').toUpperCase(), {
          longitude, latitude, postcode: clean(entry.result.postcode),
          district: clean(entry.result.admin_district),
        });
      }
    }
    return positions;
  }

  function makeLabels(report, positions, position) {
    const context = document.createElement('canvas').getContext('2d');
    context.fontKerning = 'none';
    const blocks = []; let lines = [];
    function add(text, size, weight, lineHeight, fill) {
      context.font = `${weight} ${size}px Arial`;
      for (const line of callouts.wrapText(text, 240, text => context.measureText(text).width)) lines.push({text: line, size, weight, lineHeight, fill});
    }
    for (const school of report.schools) {
      add(school.name, 18, 700, 22, '#102a43');
      const located = positions.get(school.postcode);
      // A short locality is enough on the map. Keep wards, streets, full postal
      // addresses and the incident date out of these two-field captions.
      const location = located?.district || school.postcode.slice(0, -3) || 'Location not recorded';
      add(location + (school.postcode && !located ? ' (not located)' : ''), 14, 400, 18, '#49627a');
      blocks.push(lines); lines = [];
    }
    const date = /^\d{4}-\d{2}-\d{2}$/.test(report.date || '')
      ? new Date(`${report.date}T12:00:00`).toLocaleDateString('en-GB', {day: 'numeric', month: 'short', year: 'numeric'}) : `Report ${report.id}`;
    const chunks = [[]]; let used = 0;
    for (const block of blocks) {
      const blockHeight = block.reduce((sum, line) => sum + line.lineHeight, 0);
      if (used && used + blockHeight + 5 > 320) { chunks.push([]); used = 0; }
      if (used) { chunks[chunks.length - 1].push({text: '', lineHeight: 5}); used += 5; }
      for (const line of block) {
        if (used + line.lineHeight > 320 && chunks[chunks.length - 1].length) { chunks.push([]); used = 0; }
        chunks[chunks.length - 1].push(line); used += line.lineHeight;
      }
    }
    return chunks.map((content, index) => {
      const metadata = date + (chunks.length > 1 ? ` · Part ${index + 1}/${chunks.length}` : '');
      const labelLines = chunks.length > 1 ? [...content,
        {text: `Part ${index + 1}/${chunks.length}`, size: 12, weight: 400, lineHeight: 16, fill: '#697e90'}] : content;
      const height = labelLines.reduce((sum, line) => sum + line.lineHeight, 0) + 8;
      const width = Math.ceil(Math.max(40, ...labelLines.filter(line => line.text).map(line => {
        context.font = `${line.weight} ${line.size}px Arial`; return context.measureText(line.text).width;
      }))) + 8;
      return {id: String(report.id) + (chunks.length > 1 ? `-${index + 1}` : ''), reportId: report.id, ...position,
        width, height, portOffset: height > 150 ? height / 2 : 15, metadata, lines: labelLines};
    });
  }

  function drawLabels(svg, labels) {
    const leaders = element('g', {'data-map-leaders': '', 'aria-hidden': 'true'});
    for (const label of labels) {
      const attributes = {points: label.path.map(point => `${point.x.toFixed(2)},${point.y.toFixed(2)}`).join(' '), fill: 'none', 'stroke-linecap': 'round', 'stroke-linejoin': 'round'};
      leaders.append(element('polyline', {...attributes, stroke: '#173650', 'stroke-width': 1.5, 'data-map-leader': label.id}));
    }
    svg.append(leaders);
    const layer = element('g', {'data-map-labels': ''});
    for (const label of labels) {
      const group = element('g', {'data-map-callout': label.id, 'data-map-label-report': label.reportId,
        'data-map-label-box': JSON.stringify(label.box)});
      const title = element('title'); title.textContent = label.metadata; group.append(title);
      const text = element('text', {'font-family': 'Arial, Helvetica, sans-serif', 'text-anchor': label.side === 'left' ? 'end' : 'start',
        'font-kerning': 'none', 'letter-spacing': 0, 'text-rendering': 'geometricPrecision'});
      let y = label.box.y + 4;
      for (const line of label.lines) {
        if (line.text) {
          const x = label.side === 'left' ? label.box.x + label.box.width - 4 : label.box.x + 4;
          const span = element('tspan', {x, y: y + line.size, 'font-size': line.size, 'font-weight': line.weight, fill: line.fill});
          span.textContent = line.text; text.append(span);
        }
        y += line.lineHeight;
      }
      group.append(text); layer.append(group);
    }
    return layer;
  }

  function drawMap(reports, positions, land) {
    const markers = [], labels = [];
    for (const report of reports.values()) {
      const points = report.postcodes.map(postcode => positions.get(postcode)).filter(Boolean);
      if (!points.length) continue;
      const longitude = points.reduce((sum, item) => sum + item.longitude, 0) / points.length;
      const latitude = points.reduce((sum, item) => sum + item.latitude, 0) / points.length;
      if (longitude < bounds.west || longitude > bounds.east || latitude < bounds.south || latitude > bounds.north) continue;
      const [x, y] = point(longitude, latitude);
      markers.push({id: report.id, x, y, report});
      labels.push(...makeLabels(report, positions, {x, y}));
    }
    const measuring = document.createElement('canvas').getContext('2d'); measuring.font = '700 17px Arial';
    const captions = countryLabels.map(caption => {
      const [label, lon, lat] = caption;
      const [x, y] = point(lon, lat), width = measuring.measureText(label).width + label.length * 1.2 + 4;
      return {caption, box: {x: x - width / 2, y: y - 19, width, height: 25}};
    }).filter(({box}) => markers.every(marker => Math.hypot(marker.x - Math.max(box.x, Math.min(marker.x, box.x + box.width)),
      marker.y - Math.max(box.y, Math.min(marker.y, box.y + box.height))) > 15));
    // A country caption under a blip is unreadable and traps its leader. Omit
    // that base-map caption, then protect the remaining country names as text.
    const plan = callouts.planCallouts(labels, {context: markers, obstacles: captions.map(item => item.box)});
    const sheet = map.closest('[data-monthly-map]'), template = sheet.cloneNode(true);
    for (const [index, pageLabels] of plan.pages.entries()) {
      const current = index ? template.cloneNode(true) : sheet;
      if (index) {
        current.id = `monthly-map-${index + 1}`;
        const heading = current.querySelector('h2'); heading.id = `monthly-map-title-${index + 1}`;
        current.setAttribute('aria-labelledby', heading.id); current.querySelector('[data-map-schools]')?.remove();
        (page.querySelector('[data-monthly-map]:last-of-type') || sheet).after(current);
      }
      current.dataset.mapPage = String(index + 1);
      const svg = element('svg', {viewBox: `${plan.frame.x} ${plan.frame.y} ${plan.frame.width} ${plan.frame.height}`, role: 'img',
        'aria-label': `Map of incident report locations with school and location callouts. Page ${index + 1} of ${plan.pages.length}.`});
      const description = element('desc');
      description.textContent = pageLabels.map(label => label.lines.map(line => line.text).filter(Boolean).join(' ')).join('; ');
      svg.append(description);
      const prefix = `monthly-map-${index + 1}`;
      drawBase(svg, land, plan, prefix, captions.map(item => item.caption));
      const layer = drawLabels(svg, pageLabels);
      for (const marker of markers) {
        const group = element('g', {'data-map-incident': marker.id});
        const title = element('title'); title.textContent = marker.report.names.join(', ') || `Report ${marker.id}`;
        group.append(title);
        group.append(element('circle', {cx: marker.x, cy: marker.y, r: 30, fill: `url(#${prefix}-glow)`}));
        group.append(element('circle', {cx: marker.x, cy: marker.y, r: 7, fill: '#df3850', stroke: '#fff', 'stroke-width': 2.5}));
        svg.append(group);
      }
      svg.append(layer);
      const viewport = current.querySelector('[data-map-plot]');
      viewport.style.setProperty('--map-aspect-ratio', `${plan.frame.width} / ${plan.frame.height}`);
      viewport.replaceChildren(svg); viewport.dataset.zoom = '1'; viewport.tabIndex = 0;
      viewport.setAttribute('role', 'region'); viewport.setAttribute('aria-label', 'School incident heatmap. Use the zoom controls to enlarge school and location labels.');
      current.querySelector('[data-map-tools]').hidden = false;
      current.querySelector('[data-map-zoom="out"]').disabled = true;
      current.querySelector('[data-map-note]').textContent = `${markers.length} of ${reports.size} incident reports mapped from school postcodes. `
        + (plan.pages.length > 1 ? `All markers appear on each page; school labels continue on page ${index + 1} of ${plan.pages.length}. ` : '')
        + 'Reports with several schools are plotted at their average location. Locations show towns/districts, or the postcode area when unavailable. Postcodes.io / ONS; basemap: Natural Earth.';
    }
  }

  page.addEventListener('click', event => {
    const button = event.target.closest('[data-map-zoom]');
    if (!button) return;
    const plot = button.closest('[data-monthly-map]').querySelector('[data-map-plot]'), svg = plot.querySelector('svg');
    if (!svg) return;
    const previous = Number(plot.dataset.zoom) || 1;
    const next = button.dataset.mapZoom === 'fit' ? 1 : Math.max(1, Math.min(3, previous + (button.dataset.mapZoom === 'in' ? .5 : -.5)));
    const centerX = (plot.scrollLeft + plot.clientWidth / 2) / previous, centerY = (plot.scrollTop + plot.clientHeight / 2) / previous;
    plot.dataset.zoom = String(next); svg.style.width = `${next * 100}%`; svg.style.height = `${next * 100}%`;
    window.requestAnimationFrame(() => {
      if (Number(plot.dataset.zoom) !== next) return;
      plot.scrollTo({left: next === 1 ? 0 : centerX * next - plot.clientWidth / 2,
        top: next === 1 ? 0 : centerY * next - plot.clientHeight / 2, behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth'});
    });
    const controls = button.closest('[data-map-tools]');
    controls.querySelector('[data-map-zoom="out"]').disabled = next === 1;
    controls.querySelector('[data-map-zoom="in"]').disabled = next === 3;
    controls.querySelector('[data-map-zoom="fit"]').textContent = next === 1 ? 'Fit' : `${Math.round(next * 100)}% · Fit`;
  });
  let mapDrag = null;
  page.addEventListener('pointerdown', event => {
    const plot = event.target.closest('[data-map-plot]');
    if (!plot || event.pointerType !== 'mouse' || event.button !== 0 || Number(plot.dataset.zoom) <= 1) return;
    mapDrag = {plot, pointer: event.pointerId, x: event.clientX, y: event.clientY, left: plot.scrollLeft, top: plot.scrollTop};
    plot.setPointerCapture(event.pointerId); plot.classList.add('panning'); event.preventDefault();
  });
  page.addEventListener('pointermove', event => {
    if (!mapDrag || event.pointerId !== mapDrag.pointer) return;
    mapDrag.plot.scrollLeft = mapDrag.left - event.clientX + mapDrag.x;
    mapDrag.plot.scrollTop = mapDrag.top - event.clientY + mapDrag.y;
  });
  for (const type of ['pointerup', 'pointercancel']) page.addEventListener(type, event => {
    if (!mapDrag || event.pointerId !== mapDrag.pointer) return;
    mapDrag.plot.classList.remove('panning');
    if (mapDrag.plot.hasPointerCapture(event.pointerId)) mapDrag.plot.releasePointerCapture(event.pointerId);
    mapDrag = null;
  });

  let schools;
  try {
    schools = JSON.parse(data.textContent || '[]');
    if (!Array.isArray(schools)) schools = [];
  } catch (_) {
    schools = [];
  }
  const reports = collectReports(schools);
  const postcodes = [...reports.values()].flatMap(report => report.postcodes);
  const mapReady = (async () => {
    if (!reports.size) { setMessage('No published incident reports for this month.'); return; }
    if (!postcodes.length) { setMessage('No school postcode locations are available for this month.'); return; }
    try {
      const [positions, land] = await Promise.all([locatePostcodes(postcodes), loadLand()]);
      await (document.fonts?.ready || Promise.resolve());
      drawMap(reports, positions, land);
    } catch (_) {
      setMessage('The incident map is temporarily unavailable. The report list and charts remain available.');
      note.textContent = 'The map could not be completed; no unverified positions or incomplete labels are shown. The School List remains available.';
    }
  })();

  if (printButton) printButton.addEventListener('click', async () => {
    const label = printButton.textContent;
    printButton.disabled = true;
    printButton.textContent = 'Preparing report…';
    await Promise.all([mapReady, schoolLayoutReady]);
    paginateSchoolLists();
    printButton.textContent = label;
    printButton.disabled = false;
    window.print();
  });
})();

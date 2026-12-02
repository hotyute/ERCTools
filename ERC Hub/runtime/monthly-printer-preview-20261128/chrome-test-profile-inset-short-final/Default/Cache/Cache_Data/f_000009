/* Deterministic, DOM-independent map labelling. Labels float near their actual
   markers. A bounded spatial search keeps text, markers and leaders clear, with
   obstacle-aware routing and continuation pages for genuinely crowded maps. */
((root) => {
  'use strict';
  const EPS = 1e-6;
  const distance = (a, b) => Math.hypot(a.x - b.x, a.y - b.y);
  const cross = (a, b, c) => (b.x - a.x) * (c.y - a.y) - (b.y - a.y) * (c.x - a.x);
  const clamp = (value, low, high) => Math.max(low, Math.min(high, value));
  const overlaps = (a, b, gap = 0) => a.x < b.x + b.width + gap && a.x + a.width + gap > b.x
    && a.y < b.y + b.height + gap && a.y + a.height + gap > b.y;
  function onSegment(point, a, b) {
    return Math.abs(cross(a, b, point)) < EPS && point.x >= Math.min(a.x, b.x) - EPS
      && point.x <= Math.max(a.x, b.x) + EPS && point.y >= Math.min(a.y, b.y) - EPS && point.y <= Math.max(a.y, b.y) + EPS;
  }
  function intersections(a, b, c, d) {
    if (Math.max(a.x, b.x) < Math.min(c.x, d.x) - EPS || Math.min(a.x, b.x) > Math.max(c.x, d.x) + EPS
        || Math.max(a.y, b.y) < Math.min(c.y, d.y) - EPS || Math.min(a.y, b.y) > Math.max(c.y, d.y) + EPS) return [];
    const dx = b.x - a.x, dy = b.y - a.y, ex = d.x - c.x, ey = d.y - c.y;
    const denominator = dx * ey - dy * ex;
    if (Math.abs(denominator) < EPS) {
      if (Math.abs(cross(a, b, c)) > EPS) return [];
      return [a, b, c, d].filter(point => onSegment(point, a, b) && onSegment(point, c, d));
    }
    const t = ((c.x - a.x) * ey - (c.y - a.y) * ex) / denominator;
    const u = ((c.x - a.x) * dy - (c.y - a.y) * dx) / denominator;
    return t >= -EPS && t <= 1 + EPS && u >= -EPS && u <= 1 + EPS ? [{x: a.x + t * dx, y: a.y + t * dy}] : [];
  }
  function segmentDistance(point, a, b) {
    const length = (b.x - a.x) ** 2 + (b.y - a.y) ** 2;
    const t = length ? clamp(((point.x - a.x) * (b.x - a.x) + (point.y - a.y) * (b.y - a.y)) / length, 0, 1) : 0;
    return Math.hypot(point.x - a.x - t * (b.x - a.x), point.y - a.y - t * (b.y - a.y));
  }
  function hitsRect(a, b, rectangle) {
    if (Math.max(a.x, b.x) < rectangle.x || Math.min(a.x, b.x) > rectangle.x + rectangle.width
        || Math.max(a.y, b.y) < rectangle.y || Math.min(a.y, b.y) > rectangle.y + rectangle.height) return false;
    const inside = point => point.x > rectangle.x + EPS && point.x < rectangle.x + rectangle.width - EPS
      && point.y > rectangle.y + EPS && point.y < rectangle.y + rectangle.height - EPS;
    if (inside(a) || inside(b)) return true;
    const corners = [{x: rectangle.x, y: rectangle.y}, {x: rectangle.x + rectangle.width, y: rectangle.y},
      {x: rectangle.x + rectangle.width, y: rectangle.y + rectangle.height}, {x: rectangle.x, y: rectangle.y + rectangle.height}];
    return corners.some((point, index) => intersections(a, b, point, corners[(index + 1) % 4]).length);
  }
  function tidy(points) {
    const result = [];
    for (const point of points) {
      if (result.length && distance(point, result[result.length - 1]) < EPS) continue;
      if (result.length > 1 && Math.abs(cross(result[result.length - 2], result[result.length - 1], point)) < EPS) result.pop();
      result.push(point);
    }
    return result;
  }
  function wrapText(value, maxWidth, measure) {
    const lines = [];
    let line = '';
    for (const word of String(value || '').trim().split(/\s+/).filter(Boolean)) {
      if (measure(word) > maxWidth) {
        if (line) { lines.push(line); line = ''; }
        for (const char of Array.from(word)) {
          if (line && measure(line + char) > maxWidth) { lines.push(line); line = ''; }
          line += char;
        }
      } else if (!line || measure(`${line} ${word}`) <= maxWidth) line += `${line ? ' ' : ''}${word}`;
      else { lines.push(line); line = word; }
    }
    if (line) lines.push(line);
    return lines;
  }

  const inflate = (box, amount) => ({x: box.x - amount, y: box.y - amount,
    width: box.width + amount * 2, height: box.height + amount * 2});
  function circleHitsBox(point, box, radius) {
    return Math.hypot(point.x - clamp(point.x, box.x, box.x + box.width),
      point.y - clamp(point.y, box.y, box.y + box.height)) < radius;
  }

  class Heap {
    constructor() { this.items = []; }
    push(value) {
      const items = this.items; let index = items.length; items.push(value);
      while (index) { const parent = (index - 1) >> 1; if (items[parent].priority <= value.priority) break; items[index] = items[parent]; index = parent; }
      items[index] = value;
    }
    pop() {
      const items = this.items, result = items[0], last = items.pop();
      if (items.length) {
        let index = 0;
        while (index * 2 + 1 < items.length) {
          let child = index * 2 + 1;
          if (child + 1 < items.length && items[child + 1].priority < items[child].priority) child++;
          if (items[child].priority >= last.priority) break;
          items[index] = items[child]; index = child;
        }
        items[index] = last;
      }
      return result;
    }
    get length() { return this.items.length; }
  }

  function routeClear(points, item, placed, context, obstacles, markerRadius = 9) {
    const origin = {x: item.x, y: item.y};
    for (let index = 1; index < points.length; index++) {
      const a = points[index - 1], b = points[index];
      if (obstacles.some(rectangle => hitsRect(a, b, rectangle))) return false;
      for (const marker of context) {
        if (marker.x < Math.min(a.x, b.x) - markerRadius || marker.x > Math.max(a.x, b.x) + markerRadius
            || marker.y < Math.min(a.y, b.y) - markerRadius || marker.y > Math.max(a.y, b.y) + markerRadius) continue;
        // Coincident / physically overlapping dots are one visible origin area.
        // Their short fan-out is hidden beneath the actual marker circles.
        if (distance(origin, marker) < markerRadius * 2 + EPS) continue;
        if (segmentDistance(marker, a, b) < markerRadius - EPS) return false;
      }
      for (const route of placed) for (let other = 1; other < route.path.length; other++) {
        const hits = intersections(a, b, route.path[other - 1], route.path[other]);
        if (hits.some(hit => distance(hit, origin) > 10 || distance(hit, route.path[0]) > 10)) return false;
      }
    }
    return true;
  }

  function gridRoute(item, target, placed, context, obstacles, area, step = 7) {
    const columns = Math.ceil(area.width / step) + 1, rows = Math.ceil(area.height / step) + 1;
    const point = (x, y) => ({x: Math.min(area.x + area.width, area.x + x * step), y: Math.min(area.y + area.height, area.y + y * step)});
    const origin = {x: item.x, y: item.y};
    const directions = [[1, 0], [0, 1], [-1, 0], [0, -1], [1, 1], [-1, 1], [-1, -1], [1, -1]];
    const heap = new Heap(), costs = new Map();
    const sx = Math.round((origin.x - area.x) / step), sy = Math.round((origin.y - area.y) / step);
    const clear = (a, b) => routeClear([a, b], item, placed, context, obstacles);
    for (let dx = -2; dx <= 2; dx++) for (let dy = -2; dy <= 2; dy++) {
      const x = sx + dx, y = sy + dy;
      if (x < 0 || y < 0 || x >= columns || y >= rows) continue;
      const position = point(x, y);
      if (!clear(origin, position)) continue;
      const cost = distance(origin, position), key = `${x},${y},8`;
      costs.set(key, cost); heap.push({x, y, direction: 8, cost, priority: cost + distance(position, target), previous: null});
    }
    let visited = 0;
    while (heap.length && visited++ < 4096) {
      const current = heap.pop(), position = point(current.x, current.y);
      if (current.cost > costs.get(`${current.x},${current.y},${current.direction}`) + EPS) continue;
      if (distance(position, target) <= step * 2.2 && clear(position, target)) {
        const reversed = [target]; let node = current;
        while (node) { reversed.push(point(node.x, node.y)); node = node.previous; }
        reversed.push(origin); reversed.reverse();
        // Visibility simplification keeps the grid fallback from looking like
        // a staircase. Every replacement segment is checked against obstacles.
        const smooth = [reversed[0]];
        for (let index = 0; index < reversed.length - 1;) {
          let next = reversed.length - 1;
          while (next > index + 1 && !clear(reversed[index], reversed[next])) next--;
          smooth.push(reversed[next]); index = next;
        }
        return tidy(smooth);
      }
      directions.forEach(([dx, dy], direction) => {
        const x = current.x + dx, y = current.y + dy;
        if (x < 0 || y < 0 || x >= columns || y >= rows) return;
        const next = point(x, y);
        if (!clear(position, next)) return;
        const cost = current.cost + distance(position, next) + (current.direction !== 8 && current.direction !== direction ? 9 : 0);
        const key = `${x},${y},${direction}`;
        if (cost >= (costs.get(key) ?? Infinity) - EPS) return;
        costs.set(key, cost); heap.push({x, y, direction, cost, priority: cost + distance(next, target), previous: current});
      });
    }
    return null;
  }

  function shortLeaders(item) {
    const origin = {x: item.x, y: item.y};
    const port = {x: item.side === 'left' ? item.box.x + item.box.width : item.box.x, y: item.box.y + (item.portOffset ?? item.box.height / 2)};
    const elbowX = port.x + (item.side === 'left' ? 12 : -12);
    return [
      [origin, {x: elbowX, y: port.y}, port],
      [origin, {x: elbowX, y: origin.y}, {x: elbowX, y: port.y}, port],
      [origin, {x: origin.x, y: port.y}, port],
    ].map(tidy).sort((a, b) => pathCost(a) - pathCost(b));
  }
  function leader(item, placed, context, obstacles, area) {
    const port = {x: item.side === 'left' ? item.box.x + item.box.width : item.box.x, y: item.box.y + (item.portOffset ?? item.box.height / 2)};
    const elbowX = port.x + (item.side === 'left' ? 12 : -12);
    const candidates = shortLeaders(item);
    for (const candidate of candidates) if (routeClear(candidate, item, placed, context, obstacles)) return candidate;
    // The quick elbow routes cover the normal case. Route around obstacles only
    // for the few nearest candidates being considered by the spatial search.
    if (!area) return null;
    const path = gridRoute(item, {x: elbowX, y: port.y}, placed, context, obstacles, area);
    if (!path) return null;
    const joined = tidy([...path, port]);
    return routeClear(joined, item, placed, context, obstacles) ? joined : null;
  }
  function pathCost(path) { return path.slice(1).reduce((sum, point, index) => sum + distance(point, path[index]), 0) + Math.max(0, path.length - 2) * 10; }

  function planCallouts(input, options = {}) {
    const items = [...input].sort((a, b) => a.y - b.y || a.x - b.x || String(a.id).localeCompare(String(b.id)));
    if (items.some(item => !Number.isFinite(item.x) || !Number.isFinite(item.y) || !Number.isFinite(item.height)
        || !(item.height > 0) || (item.width !== undefined && (!Number.isFinite(item.width) || item.width <= 0)))) throw new Error('Invalid map callout geometry.');
    const context = options.context || items;
    const labelWidth = options.labelWidth || 220;
    const minimumX = Math.min(250, ...context.map(item => item.x));
    const maximumX = Math.max(600, ...context.map(item => item.x));
    const left = Math.min(-14, minimumX - labelWidth - 32), right = Math.max(862, maximumX + labelWidth + 32);
    const frame = {x: left, y: -96, width: right - left, height: 1092};
    const compass = {x: (left + right) / 2 - 18, y: -85, width: 36, height: 66};
    const area = {x: frame.x + 8, y: frame.y + 8, width: frame.width - 16, height: frame.height - 16};
    const extraObstacles = [compass, ...(options.obstacles || [])];
    const boundaries = [...extraObstacles.map(box => ({box, gap: 6})),
      ...context.map(marker => ({box: {x: marker.x - 15, y: marker.y - 15, width: 30, height: 30}, gap: 6}))];
    function choicesFor(item, neighbours = [], reusable = []) {
      const width = item.width || labelWidth, height = item.height;
      const offset = item.portOffset ?? height / 2;
      const vertical = [...new Set([0, -22, 22, -height - 10, height + 10, -55, 55, -95, 95, -140, 140, -190, 190,
        -Math.max(230, height / 2), Math.max(230, height / 2)])];
      const edges = [...(reusable.length ? [] : boundaries), ...neighbours.map(other => ({box: other.box, gap: 10}))];
      const baseTops = vertical.map(dy => item.y + dy - offset);
      // Sample the actual edges of free space as well as nearby offsets. A
      // usable gap can fall between two offsets, particularly above a caption.
      const tops = [...new Set([...(reusable.length ? [] : baseTops), ...edges.flatMap(({box, gap}) => [box.y - height - gap, box.y + box.height + gap])])]
        .filter(top => Math.abs(top + offset - item.y) <= Math.max(250, height + 15));
      // Refinement shares the precomputed geometry and only adds positions
      // revealed by the current neighbouring labels.
      const choices = [...reusable], seen = new Set(reusable.map(candidate => {
        const portX = candidate.side === 'right' ? candidate.box.x : candidate.box.x + candidate.box.width;
        return `${candidate.side}:${portX.toFixed(4)},${candidate.box.y.toFixed(4)}`;
      }));
      function add(side, portX, top) {
        const horizontal = (portX - item.x) * (side === 'right' ? 1 : -1), dy = top + offset - item.y;
        if (horizontal < 18 || horizontal > 160 || Math.abs(dy) > Math.max(250, height + 15)) return;
        const key = `${side}:${portX.toFixed(4)},${top.toFixed(4)}`;
        if (seen.has(key)) return; seen.add(key);
        const box = {x: side === 'right' ? portX : portX - width, y: top, width, height};
        if (box.x < area.x || box.y < area.y || box.x + width > area.x + area.width || box.y + height > area.y + area.height
            || extraObstacles.some(other => overlaps(box, other, 4)) || context.some(marker => circleHitsBox(marker, box, 15))) return;
        const candidate = {...item, side, box, sector: side + (dy < -15 ? '-up' : dy > 15 ? '-down' : '-level'),
          proximity: Math.hypot(horizontal, dy) + Math.abs(dy) * .08};
        // Static routes are shared across all search states. Only other labels
        // and their leaders need rechecking when comparing arrangements.
        candidate.routes = shortLeaders(candidate).filter(path => routeClear(path, candidate, [], context,
          [...extraObstacles, inflate(box, -.15)]));
        candidate.minimum = candidate.proximity + (candidate.routes.length ? pathCost(candidate.routes[0]) * .4 : 150);
        choices.push(candidate);
      }
      for (const side of ['right', 'left']) {
        for (const gap of [28, 44, 68, 96, 132]) for (const top of tops) add(side, item.x + (side === 'right' ? gap : -gap), top);
        for (const {box, gap} of edges) {
          const ports = side === 'right' ? [box.x + box.width + gap, box.x - width - gap]
            : [box.x - gap, box.x + box.width + width + gap];
          for (const port of ports) for (const top of [...baseTops, box.y - height - gap, box.y + box.height + gap]) add(side, port, top);
        }
      }
      return choices.sort((a, b) => a.minimum - b.minimum || a.box.y - b.box.y || a.box.x - b.box.x);
    }
    const candidates = new Map(items.map(item => [item.id, choicesFor(item)]));
    function fits(candidate, placed) {
      const clearBox = inflate(candidate.box, 4);
      return placed.every(other => !overlaps(candidate.box, other.box, 9)
        && other.path.slice(1).every((point, index) => !hitsRect(other.path[index], point, clearBox)));
    }
    function connect(candidate, placed, routed) {
      const boxes = placed.map(other => inflate(other.box, 4));
      let path = candidate.routes.find(path => routeClear(path, candidate, placed, [], boxes));
      if (!path && routed) path = leader(candidate, placed, context, [...extraObstacles, ...boxes, inflate(candidate.box, -.15)], area);
      return path ? {...candidate, path} : null;
    }
    function fanPenalty(a, b) {
      const separation = distance(a, b);
      if (separation >= 105) return 0;
      const ap = a.path[a.path.length - 1], bp = b.path[b.path.length - 1];
      const ax = ap.x - a.x, ay = ap.y - a.y, bx = bp.x - b.x, by = bp.y - b.y;
      const lengths = Math.hypot(ax, ay) * Math.hypot(bx, by);
      const similarity = lengths ? (ax * bx + ay * by) / lengths : 0;
      // Nearby blips should fan into different available spaces rather than
      // produce a bundle of long, similarly directed leaders.
      return Math.max(0, similarity - .45) * 45 * (1 - separation / 105);
    }
    const ownCost = item => item.proximity + pathCost(item.path) * .4;
    const incrementalCost = (item, others) => ownCost(item) + others.reduce((sum, other) => sum + fanPenalty(item, other), 0);
    function totalCost(placed) {
      return placed.reduce((sum, item, index) => sum + incrementalCost(item, placed.slice(0, index)), 0);
    }
    function futurePressure(placed, remaining) {
      let pressure = 0;
      for (const item of remaining) {
        const choices = candidates.get(item.id);
        let best = Infinity, checked = 0;
        for (const candidate of choices) {
          if (candidate.minimum >= best || checked++ > 80) break;
          if (!candidate.routes.length || !fits(candidate, placed)) continue;
          const connected = connect(candidate, placed, false);
          if (connected) best = Math.min(best, incrementalCost(connected, placed));
        }
        pressure += Number.isFinite(best) ? Math.max(0, best - choices[0].minimum) : 400;
      }
      return pressure;
    }
    function refine(placed) {
      placed = [...placed];
      for (let pass = 0; pass < 3; pass++) {
        let moved = false;
        const order = [...placed].sort((a, b) => pathCost(b.path) - pathCost(a.path) || String(a.id).localeCompare(String(b.id)));
        for (const previous of order) {
          const others = placed.filter(item => item.id !== previous.id);
          let best = placed.find(item => item.id === previous.id), cost = incrementalCost(best, others);
          for (const candidate of choicesFor(previous, others, candidates.get(previous.id))) {
            if (candidate.minimum > cost + EPS || !fits(candidate, others)) continue;
            const connected = connect(candidate, others, false);
            if (!connected) continue;
            const next = incrementalCost(connected, others);
            if (next < cost - EPS) {best = connected; cost = next;}
          }
          if (best !== placed.find(item => item.id === previous.id)) {placed = [...others, best]; moved = true;}
        }
        if (!moved) break;
      }
      return {placed, cost: totalCost(placed)};
    }
    function layout(subset) {
      if (subset.some(item => !candidates.get(item.id).length)) return null;
      const density = item => subset.reduce((sum, other) => sum + (distance(item, other) < 120 ? 1 : 0), 0);
      const orders = [
        [...subset].sort((a, b) => density(b) - density(a) || b.height - a.height || a.y - b.y || String(a.id).localeCompare(String(b.id))),
        [...subset].sort((a, b) => candidates.get(a.id).length - candidates.get(b.id).length || b.height - a.height || a.y - b.y),
        [...subset].sort((a, b) => a.y - b.y || a.x - b.x),
      ];
      const complete = [];
      for (const diverse of [false, true]) for (const order of orders) {
        // Retain several plausible nearby arrangements. This avoids pinning an
        // early label in the only clear space available to a later neighbour.
        let states = [{placed: [], cost: 0}];
        for (const [index, item] of order.entries()) {
          const next = [];
          for (const state of states) {
            let accepted = 0; const sectors = new Set();
            for (const candidate of candidates.get(item.id)) {
              if ((diverse && sectors.has(candidate.sector)) || !fits(candidate, state.placed)) continue;
              const placed = connect(candidate, state.placed, false);
              if (!placed || pathCost(placed.path) > Math.max(290, item.height + 80)) continue;
              next.push({placed: [...state.placed, placed], cost: state.cost + incrementalCost(placed, state.placed)});
              sectors.add(candidate.sector);
              if (++accepted >= (diverse ? 6 : 4)) break;
            }
            if (!accepted && subset.length <= 4 && state === states[0]) {
              for (const candidate of candidates.get(item.id).filter(candidate => fits(candidate, state.placed)).slice(0, 2)) {
                const placed = connect(candidate, state.placed, true);
                if (placed && pathCost(placed.path) <= Math.max(290, item.height + 80)) {
                  next.push({placed: [...state.placed, placed], cost: state.cost + incrementalCost(placed, state.placed)});
                }
              }
            }
          }
          // Retain space for nearby captions that have yet to be placed. A
          // locally cheap choice must not push a neighbour into a long detour.
          const remaining = order.slice(index + 1).filter(other => distance(item, other) < 220)
            .sort((a, b) => distance(item, a) - distance(item, b)).slice(0, 6);
          for (const state of next) state.rank = state.cost + futurePressure(state.placed, remaining);
          states = next.sort((a, b) => a.rank - b.rank || a.cost - b.cost).slice(0, 28);
          if (!states.length) break;
        }
        if (states[0]?.placed.length === subset.length) complete.push(states[0]);
      }
      if (!complete.length) return null;
      const seen = new Set();
      const alternatives = complete.sort((a, b) => a.cost - b.cost).filter(plan => {
        const signature = [...plan.placed].sort((a, b) => String(a.id).localeCompare(String(b.id)))
          .map(item => [item.id, item.side, item.box.x, item.box.y, item.path]);
        const key = JSON.stringify(signature);
        if (seen.has(key)) return false; seen.add(key); return true;
      }).slice(0, 3).map(plan => refine(plan.placed));
      return alternatives.sort((a, b) => a.cost - b.cost)[0].placed.sort((a, b) => String(a.id).localeCompare(String(b.id)))
        .map(({routes, minimum, ...item}) => item);
    }
    function paginate(subset) {
      const result = layout(subset);
      if (result) return [result];
      if (subset.length <= 1) throw new Error('The map callout cannot fit at a readable size.');
      const middle = Math.ceil(subset.length / 2);
      return [...paginate(subset.slice(0, middle)), ...paginate(subset.slice(middle))];
    }
    return {frame, compass, pages: items.length ? paginate(items) : [[]]};
  }
  const api = {wrapText, planCallouts, intersections, overlaps};
  if (typeof module !== 'undefined' && module.exports) module.exports = api;
  else root.ERCHubMapCallouts = Object.freeze(api);
})(typeof window !== 'undefined' ? window : globalThis);

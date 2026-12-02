import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {createRequire} from 'node:module';
const {planCallouts, wrapText, intersections, overlaps} = createRequire(import.meta.url)('../public/assets/map-callouts.js');
assert.deepEqual(intersections({x: 0, y: 0}, {x: 10, y: 10}, {x: 0, y: 10}, {x: 10, y: 0}), [{x: 5, y: 5}]);
assert.deepEqual(intersections({x: 0, y: 0}, {x: 10, y: 0}, {x: 0, y: 1}, {x: 10, y: 1}), []);
assert.equal(intersections({x: 0, y: 0}, {x: 10, y: 0}, {x: 5, y: 0}, {x: 15, y: 0}).length, 2);
assert.deepEqual(wrapText('Long School Name', 11, value => value.length), ['Long School', 'Name']);
assert.equal(wrapText('ABCDEFGHIJKLMNOPQRSTUVWXYZ', 8, value => value.length).join(''), 'ABCDEFGHIJKLMNOPQRSTUVWXYZ');
assert.equal(wrapText('👩🏽‍🏫 学校', 8, value => Array.from(value).length).join(' '), '👩🏽‍🏫 学校');
const close = (a, b) => Math.hypot(a.x - b.x, a.y - b.y);
const sparse = [{id: 'north', x: 440, y: 180, width: 155, height: 48},
  {id: 'west', x: 350, y: 460, width: 90, height: 48}, {id: 'south', x: 540, y: 780, width: 210, height: 48}];
const nearby = planCallouts(sparse);
assert.equal(nearby.pages.length, 1);
assert.ok(nearby.pages[0].every(label => close(label.path[0], label.path.at(-1)) < 45), 'Uncrowded captions belong next to their markers.');
assert.equal(new Set(nearby.pages[0].map(label => label.box.x)).size, 3, 'Label positions are independent of fixed side columns.');
function verify(items, plan) {
  assert.deepEqual(plan.pages.flatMap(page => page.map(item => item.id)).sort(), items.map(item => item.id).sort(), 'No callout may be lost or duplicated.');
  for (const page of plan.pages) {
    for (const item of page) {
      assert.deepEqual(item.path[0], {x: item.x, y: item.y}, 'Leaders must start at their true geographic marker.');
      assert.ok(item.box.x >= plan.frame.x && item.box.x + item.box.width <= plan.frame.x + plan.frame.width);
      assert.ok(item.box.y >= plan.frame.y && item.box.y + item.box.height <= plan.frame.y + plan.frame.height);
      for (const other of page) if (item !== other) {
        assert.ok(!overlaps(item.box, other.box, 1), 'Label rectangles must have a clear gap.');
        for (let a = 1; a < item.path.length; a++) for (let b = 1; b < other.path.length; b++) {
          const hits = intersections(item.path[a - 1], item.path[a], other.path[b - 1], other.path[b]);
          assert.ok(hits.every(hit => close(hit, item.path[0]) <= 10 && close(hit, other.path[0]) <= 10), 'Leaders may share their marker origin, but cannot cross elsewhere.');
        }
      }
    }
  }
}
let seed = 83;
const random = () => ((seed = (seed * 1664525 + 1013904223) >>> 0) / 4294967296);
const scenarios = [
  ['normal month', Array.from({length: 11}, (_, index) => ({id: String(index + 1), x: 280 + random() * 300, y: 120 + random() * 690, height: 64 + (index % 3) * 20}))],
  ['southern cluster', Array.from({length: 16}, (_, index) => ({id: String(index + 1), x: 500 + random() * 100, y: 680 + random() * 90, height: 76 + (index % 2) * 20}))],
  ['same postcode', Array.from({length: 11}, (_, index) => ({id: String(index + 1), x: 520, y: 740, height: 76}))],
  ['long names and many reports', Array.from({length: 44}, (_, index) => ({id: String(index + 1), x: 280 + random() * 310, y: 50 + random() * 810, height: 116 + (index % 4) * 40}))],
];
for (const [name, items] of scenarios) {
  const started = performance.now(), plan = planCallouts(items);
  verify(items, plan);
  assert.deepEqual(planCallouts([...items].reverse()), plan, 'The plan must be deterministic, including input ordering.');
  console.log(`${name}: ${items.length} complete labels, ${plan.pages.length} page(s), no label/leader collisions (${Math.round(performance.now() - started)}ms).`);
}
assert.throws(() => planCallouts([{id: 'bad', x: NaN, y: 200, height: 40}]), /geometry/);
// Anonymous geometry from the reported cluster: the narrow free space above
// the western base-map caption must be considered, between sampled offsets.
const fixture = JSON.parse(readFileSync(new URL('./fixtures/school-map-cluster.json', import.meta.url)));
const cluster = planCallouts(fixture.input, fixture.options);
verify(fixture.input, cluster);
assert.equal(cluster.pages.length, 1);
const westernCaption = fixture.options.obstacles.find(box => box.y > 640);
assert.ok(cluster.pages[0].some(item => item.x > 480 && item.x < 520 && item.y > 640 && item.y < 740
  && item.side === 'left' && item.box.y + item.box.height <= westernCaption.y - 4
  && item.box.y + item.box.height > westernCaption.y - 55
  && item.box.x < westernCaption.x + 60 && item.box.x + item.box.width > westernCaption.x + westernCaption.width),
  'The central cluster must use the clear gap to its north-west instead of bundling every caption below it.');
assert.deepEqual(planCallouts([...fixture.input].reverse(), fixture.options), cluster);
console.log('Reported cluster: all 11 captions fit one page; the north-west gap is used without label/leader collisions.');

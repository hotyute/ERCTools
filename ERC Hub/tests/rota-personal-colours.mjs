import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../public/assets/rota-personal-colours.js', import.meta.url), 'utf8');
const context = { window: {} };
runInNewContext(source, context);
const colours = context.window.ERCHubRotaColours;

const root = (day = '', night = '', today = '#C7E7DF') => {
  const values = new Map([['--rota-today-highlight', today]]);
  const classes = new Set();
  return {
    dataset: { rotaDayColour: day, rotaNightColour: night },
    classList: { add: (name) => classes.add(name) },
    style: {
      setProperty: (name, value) => values.set(name, value),
      getPropertyValue: (name) => values.get(name) || '',
    },
    values,
    classes,
  };
};

test('no personal colour leaves duty totals at their CSS defaults', () => {
  const person = root();
  colours.applyToRoot(person);
  assert.equal(person.values.has('--rota-day-duty-bg'), false);
  assert.equal(person.values.has('--rota-night-duty-bg'), false);
  assert.equal(person.classes.size, 0);
});

test('personal colours change only duty totals, not shift-tile variables', () => {
  const person = root('#123456', '#F0E0D0');
  colours.applyToRoot(person);
  assert.equal(person.values.get('--rota-day-duty-bg'), '#123456');
  assert.equal(person.values.get('--rota-night-duty-bg'), '#F0E0D0');
  assert.equal(person.values.has('--day'), false);
  assert.equal(person.values.has('--night'), false);
  assert.ok(person.classes.has('rota-day-duty-personalised'));
  assert.ok(person.classes.has('rota-night-duty-personalised'));
  assert.equal(colours.inkFor('#123456'), '#ffffff');
  assert.equal(colours.inkFor('#F0E0D0'), '#14263b');
});

test('the current-day highlight and duty totals stay scoped to a rota root', () => {
  const person = root('#123456', '', '#1A3544');
  colours.applyToRoot(person);
  assert.equal(person.values.get('--rota-day-duty-bg'), '#123456');
  assert.equal(person.values.has('--rota-night-duty-bg'), false);
  assert.equal(person.values.get('--rota-today-ink'), '#ffffff');
});

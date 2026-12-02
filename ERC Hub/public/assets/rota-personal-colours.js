(() => {
  'use strict';

  const validColour = (value) => /^#[0-9a-f]{6}$/i.test(String(value || ''));
  const luminanceFor = (colour) => {
    const channels = [1, 3, 5].map((offset) => {
      const value = Number.parseInt(colour.slice(offset, offset + 2), 16) / 255;
      return value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4;
    });
    return channels[0] * 0.2126 + channels[1] * 0.7152 + channels[2] * 0.0722;
  };
  const inkFor = (colour) => {
    if (!validColour(colour)) return '#14263b';
    const luminance = luminanceFor(colour);
    const whiteContrast = 1.05 / (luminance + 0.05);
    const darkContrast = (luminance + 0.05) / (luminanceFor('#14263b') + 0.05);
    return whiteContrast > darkContrast ? '#ffffff' : '#14263b';
  };

  const pendingStripeFor = (colour, shiftCode = '') => {
    if (String(shiftCode).toUpperCase() === 'DO' || !validColour(colour) || inkFor(colour) === '#ffffff') return { colour: '#ffffff', opacity: 32 };
    // Scale each channel equally to retain the shift's hue. A gentle 10%
    // darkening shows the hatch without competing with dark shift lettering.
    const shade = '#' + [1, 3, 5].map((offset) => Math.round(Number.parseInt(colour.slice(offset, offset + 2), 16) * 0.90)
      .toString(16).padStart(2, '0')).join('');
    return { colour: shade, opacity: 100 };
  };

  const overrideFor = (root, effect) => {
    const value = effect === 'day' ? root.dataset.rotaDayColour
      : effect === 'night' ? root.dataset.rotaNightColour : '';
    return validColour(value) ? value.toUpperCase() : null;
  };

  const applyToRoot = (root) => {
    const today = root.style.getPropertyValue('--rota-today-highlight').trim();
    if (validColour(today)) root.style.setProperty('--rota-today-ink', inkFor(today));
    for (const effect of ['day', 'night']) {
      const override = overrideFor(root, effect);
      if (!override) continue;
      root.style.setProperty(`--rota-${effect}-duty-bg`, override);
      root.style.setProperty(`--rota-${effect}-duty-ink`, inkFor(override));
      root.classList.add(`rota-${effect}-duty-personalised`);
    }
  };

  window.ERCHubRotaColours = { inkFor, pendingStripeFor, applyToRoot };
})();

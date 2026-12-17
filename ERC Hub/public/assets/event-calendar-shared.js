(() => {
  'use strict';
  const hub = window.ERCHub;
  if (!hub) return;
  const dateLabel = value => new Intl.DateTimeFormat('en-GB', {day:'numeric',month:'short',year:'numeric',timeZone:'UTC'}).format(new Date(`${value}T12:00:00Z`));
  const timeLabel = event => event.all_day ? 'All day' : `${event.start_time}–${event.end_time}`;
  const rotaTitle = event => (event.linked_rota ? event.rota_title : null) ?? event.title;
  const categoryStyle = (node, event) => {
    if (/^#[0-9a-f]{6}$/i.test(event.color || '')) node.style.setProperty('--event-bg', event.color);
    if (/^#[0-9a-f]{6}$/i.test(event.text_color || '')) node.style.setProperty('--event-ink', event.text_color);
    return node;
  };
  const eventUrl = (event, date = event.occurrence_start || event.start_date) => {
    const occurrence = event.occurrence_date ? `&occurrence_date=${encodeURIComponent(event.occurrence_date)}` : '';
    return hub.url(`/tools/event-calendar?date=${encodeURIComponent(date)}&event=${Number(event.id)}${occurrence}`);
  };
  function styleText(node, event, scope = 'title', options = {}) {
    if (event.text_format?.[scope]) hub.textFormatting.apply(node, event.text_format[scope], { boldWeight:'700',normalWeight:'400',...options });
    if (node && scope === 'title' && event.status === 'cancelled') node.style.textDecorationLine = event.text_format?.title?.is_underline ? 'underline line-through' : 'line-through';
    return node;
  }
  function calendarIcon() {
    const icon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    icon.setAttribute('class', 'rota-calendar-event-icon');
    icon.setAttribute('viewBox', '0 0 24 24');
    icon.setAttribute('aria-hidden', 'true');
    icon.setAttribute('focusable', 'false');
    const drawing = document.createElementNS('http://www.w3.org/2000/svg', 'path');
    drawing.setAttribute('d', 'M5 5h14a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2Zm2-3v6m10-6v6M3 11h18M7 15h3m4 0h3m-10 3h3');
    icon.append(drawing);
    return icon;
  }
  function rotaLink(event, date, canOpenCalendar = true) {
    const link = categoryStyle(document.createElement(canOpenCalendar ? 'a' : 'div'), event);
    const title = rotaTitle(event);
    link.className = `rota-calendar-event${event.status === 'tentative' ? ' tentative' : ''}`;
    if (canOpenCalendar) {
      link.href = eventUrl(event, date);
      link.dataset.calendarEventId = String(event.id);
    }
    link.dataset.liveKey = `calendar:${event.occurrence_key}`;
    const label = document.createElement('span');
    label.className = 'rota-calendar-event-label';
    label.textContent = `${event.all_day ? '' : `${event.start_time} `}${title}`;
    styleText(label, event);
    link.append(calendarIcon(), label);
    link.title = `${title} · ${timeLabel(event)}${event.location ? ` · ${event.location}` : ''}`;
    if (canOpenCalendar) link.setAttribute('aria-label', `${link.title} · Open in Event Calendar`);
    return link;
  }
  function rotaSummary(events) {
    if (!events.length) return null;
    const palettes = new Map();
    events.forEach(event => {
      const background = /^#[0-9a-f]{6}$/i.test(event.color || '') ? event.color.toUpperCase() : '#E8F4F1';
      const ink = /^#[0-9a-f]{6}$/i.test(event.text_color || '') ? event.text_color.toUpperCase() : '#174F49';
      const key = `${background}:${ink}`;
      if (!palettes.has(key)) palettes.set(key, { background, ink, names: new Set() });
      palettes.get(key).names.add(event.category_name || 'Event');
    });
    const summary = document.createElement('button');
    summary.type = 'button';
    summary.className = `rota-calendar-summary${events.every(event => event.status === 'tentative') ? ' tentative' : ''}`;
    summary.dataset.liveKey = 'calendar-summary';
    summary.setAttribute('aria-controls', 'rota-day-note-reader');
    summary.setAttribute('aria-expanded', 'false');
    summary.setAttribute('aria-haspopup', 'dialog');
    const total = `${events.length} linked ${events.length === 1 ? 'event' : 'events'}`;
    const categories = [...new Set(events.map(event => event.category_name || 'Event'))].join(', ');
    summary.setAttribute('aria-label', `${total} · ${categories} · View full day details`);
    summary.title = `${total}\n${events.map(event => `${rotaTitle(event)} · ${timeLabel(event)} · ${event.category_name || 'Event'}`).join('\n')}\nView linked events`;
    if (palettes.size === 1) categoryStyle(summary, events[0]);
    const count = document.createElement('span');
    count.className = 'rota-calendar-event-count';
    count.dataset.liveKey = 'calendar-count';
    count.setAttribute('aria-hidden', 'true');
    count.textContent = String(events.length);
    const colours = document.createElement('span');
    colours.className = 'rota-calendar-event-colours';
    colours.setAttribute('aria-hidden', 'true');
    palettes.forEach(({ background, ink, names }, key) => {
      const colour = document.createElement('i');
      colour.className = 'rota-calendar-event-colour';
      colour.dataset.liveKey = `colour:${key}`;
      colour.style.setProperty('--event-bg', background);
      colour.style.setProperty('--event-ink', ink);
      colour.title = [...names].join(', ');
      colours.append(colour);
    });
    summary.append(calendarIcon(), count, colours);
    return summary;
  }
  function daySettings(section, {onChange = () => {}} = {}) {
    if (!section) return {open:() => {}};
    hub.createDisclosure(section);
    const content = section.querySelector('[data-rota-calendar-list]');
    const browse = section.querySelector('[data-rota-calendar-browse]');
    const add = section.querySelector('[data-rota-calendar-new]');
    let sequence = 0;
    const setMessage = message => { const p = document.createElement('p'); p.className = 'event-help'; p.textContent = message; content.replaceChildren(p); };
    async function open(date, hidden = false) {
      const token = ++sequence;
      section.hidden = hidden;
      if (hidden) return;
      browse.href = hub.url(`/tools/event-calendar?date=${date}`);
      add.href = hub.url(`/tools/event-calendar?date=${date}&new=1`);
      add.hidden = true;
      setMessage('Loading calendar events…');
      try {
        const response = await hub.api(`/api/event-calendar?from=${date}&to=${date}`);
        if (token !== sequence) return;
        const data = response.data;
        add.hidden = !data.can_write;
        content.replaceChildren();
        if (!data.events.length) setMessage('No calendar events on this date.');
        data.events.forEach(event => {
          const row = document.createElement('div'); row.className = 'rota-calendar-setting';
          row.append(rotaLink(event, date));
          const label = document.createElement('label'); label.className = 'event-check';
          const input = document.createElement('input'); input.type = 'checkbox'; input.checked = event.linked_rota;
          input.disabled = !event.can_link_rota || event.status === 'cancelled';
          input.setAttribute('aria-label', `Show ${rotaTitle(event)} on the Rota`);
          const copy = document.createElement('span'); copy.textContent = event.status === 'cancelled' ? 'Cancelled' : 'On Rota';
          label.append(input,copy); row.append(label); content.append(row);
          input.addEventListener('change', async () => {
            input.disabled = true;
            try {
              const saved = await hub.api(`/api/event-calendar/${event.id}/rota`, {method:'POST',body:{version:event.version,linked_rota:input.checked}});
              Object.assign(event,saved.event);
              row.firstElementChild.replaceWith(rotaLink(event, date));
              input.setAttribute('aria-label', `Show ${rotaTitle(event)} on the Rota`);
              await onChange();
              hub.toast(event.linked_rota ? 'Event linked to Rota' : 'Event unlinked', rotaTitle(event));
            } catch (error) { input.checked = event.linked_rota; hub.toast('Event link not saved',error.message,'error'); }
            finally { input.disabled = !event.can_link_rota || event.status === 'cancelled'; }
          });
        });
      } catch (error) { if (token === sequence) setMessage(`Calendar unavailable: ${error.message}`); }
    }
    return {open};
  }
  hub.events = Object.freeze({dateLabel,timeLabel,categoryStyle,eventUrl,rotaLink,rotaSummary,daySettings,styleText});
})();

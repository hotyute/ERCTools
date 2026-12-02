<?php
// The original report's four response drawings; the figures remain generated
// from the same response breakdown as the donut and table.
$responseIcons = [
    'partial' => '<svg viewBox="0 0 64 64" fill="none"><path d="M32 6l21 8v17c0 12.7-8.2 22.4-21 27C19.2 53.4 11 43.7 11 31V14l21-8z" stroke="currentColor" stroke-width="5"/><path d="M24 33v-6a8 8 0 0116 0v6" stroke="currentColor" stroke-width="5" stroke-linecap="round"/><rect x="21" y="32" width="22" height="16" rx="3" fill="currentColor"/></svg>',
    'precautionary' => '<svg viewBox="0 0 64 64" fill="none"><path d="M32 6l21 8v16c0 13-8.4 22.8-21 28-12.6-5.2-21-15-21-28V14l21-8z" fill="currentColor" opacity=".98"/><path d="M32 19v20" stroke="white" stroke-width="6" stroke-linecap="round"/><circle cx="32" cy="47" r="3.8" fill="white"/></svg>',
    'lockdown' => '<svg viewBox="0 0 64 64" fill="none"><path d="M20 29v-8a12 12 0 1124 0v8" stroke="currentColor" stroke-width="6" stroke-linecap="round"/><rect x="15" y="28" width="34" height="27" rx="5" fill="currentColor"/><path d="M32 38v8" stroke="white" stroke-width="5" stroke-linecap="round"/></svg>',
    'evacuation' => '<svg viewBox="0 0 64 64" fill="none"><path d="M40 11h14v42H40" stroke="currentColor" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"/><path d="M28 25l8 7-7 20" stroke="currentColor" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"/><path d="M21 38l-9 10" stroke="currentColor" stroke-width="5" stroke-linecap="round"/><path d="M24 22l-7 8h-8" stroke="currentColor" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"/><circle cx="29" cy="13" r="5" fill="currentColor"/></svg>',
];
?>
<div class="monthly-response-cards" aria-label="Response Type Totals">
  <?php foreach ($values as $key => $value): ?>
  <div style="--response-colour:<?= e($colours[$key]) ?>;--response-count-digits:<?= max(2, strlen((string) $value)) ?>" data-response-card="<?= e($key) ?>">
    <span class="monthly-response-icon" aria-hidden="true"><?= $responseIcons[$key] ?></span>
    <div class="monthly-response-content"><span class="monthly-response-label"><?= e(mb_convert_case($labels[$key], MB_CASE_TITLE, 'UTF-8')) ?></span><strong><?= e($value) ?></strong></div>
  </div>
  <?php endforeach; ?>
</div>

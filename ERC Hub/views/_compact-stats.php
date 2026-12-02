<?php
require_once dirname(__DIR__) . '/src/HubIcon.php';
// Modules supply labels, already-formatted values and optional hooks; the card
// structure, escaping, icons and filter control belong to this shared view.
$statEscape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$statAttributes = static function (array $attributes) use ($statEscape): string {
    $markup = '';
    foreach ($attributes as $name => $value) {
        if ($value === null || !preg_match('/^(?:(?:data|aria)-[a-z0-9-]+|title)$/D', (string) $name)) continue;
        $markup .= ' ' . $name . '="' . $statEscape(is_bool($value) ? ($value ? 'true' : 'false') : $value) . '"';
    }
    return $markup;
};
?>
<?php foreach ($statCards as $statCard): ?>
  <?php
  $statIsFilter = isset($statCard['filter_key']);
  $statTag = $statIsFilter ? 'button' : (($statCard['tag'] ?? '') === 'span' ? 'span' : 'article');
  $statClass = trim(($statCard['class'] ?? '') . ($statIsFilter ? ' compact-stat-filter' : ''));
  $statAttrs = $statCard['attrs'] ?? [];
  if ($statIsFilter) {
      $statSubject = $statCard['filter_subject'] ?? 'items';
      $statAttrs += ['data-stat-filter' => $statCard['filter_key'], 'data-stat-label' => $statCard['label'], 'aria-pressed' => false,
          'aria-label' => 'Show ' . strtolower($statCard['label']) . ' ' . $statSubject . ' (' . $statCard['value'] . ')',
          'title' => 'Show ' . strtolower($statCard['label']) . ' ' . $statSubject];
  }
  $statValueAttrs = $statCard['value_attrs'] ?? [];
  if (isset($statCard['key'])) $statValueAttrs += ['data-stat-value-key' => $statCard['key']];
  $statLabelTag = ($statCard['label_tag'] ?? '') === 'span' ? 'span' : 'small';
  $statHasIcon = !empty($statCard['icon_name']) || !empty($statCard['icon']);
  ?>
  <<?= $statTag ?><?= $statIsFilter ? ' type="button"' : '' ?><?= $statClass === '' ? '' : ' class="' . $statEscape($statClass) . '"' ?><?= $statAttributes($statAttrs) ?>>
    <?php if ($statHasIcon): ?><span class="compact-stat-icon <?= $statEscape($statCard['icon_class'] ?? '') ?>" aria-hidden="true"><?= isset($statCard['icon_name']) ? ERCHub\HubIcon::svg($statCard['icon_name']) : $statEscape($statCard['icon']) ?></span><div class="compact-stat-content"><?php endif; ?>
    <?php if (!empty($statCard['label_first'])): ?> <<?= $statLabelTag ?>><?= $statEscape($statCard['label']) ?></<?= $statLabelTag ?>> <?php endif; ?>
    <strong<?= empty($statCard['value_class']) ? '' : ' class="' . $statEscape($statCard['value_class']) . '"' ?><?= $statAttributes($statValueAttrs) ?>><?= $statEscape($statCard['value']) ?><?php if (isset($statCard['suffix'])): ?><small><?= $statEscape($statCard['suffix']) ?></small><?php endif; ?></strong>
    <?php if (empty($statCard['label_first'])): ?> <<?= $statLabelTag ?>><?= $statEscape($statCard['label']) ?></<?= $statLabelTag ?>> <?php endif; ?>
    <?php if (isset($statCard['detail'])): ?>
      <?php $statDetailTag = in_array($statCard['detail_tag'] ?? '', ['small', 'em'], true) ? $statCard['detail_tag'] : 'span'; ?>
      <<?= $statDetailTag ?> class="compact-stat-detail"<?= $statAttributes($statCard['detail_attrs'] ?? []) ?>>
        <?php if (is_array($statCard['detail'])): ?>
          <?= $statEscape($statCard['detail']['text']) ?> <time datetime="<?= $statEscape($statCard['detail']['datetime']) ?>" title="<?= $statEscape($statCard['detail']['title']) ?>"><?= $statEscape($statCard['detail']['label']) ?></time>
        <?php else: ?><?= $statEscape($statCard['detail']) ?><?php endif; ?>
      </<?= $statDetailTag ?>>
    <?php endif; ?>
    <?php if ($statHasIcon): ?></div><?php endif; ?>
    <?php if ($statIsFilter): ?><?= ERCHub\HubIcon::svg('funnel', 'compact-stat-filter-icon') ?><?php endif; ?>
  </<?= $statTag ?>>
<?php endforeach; ?>

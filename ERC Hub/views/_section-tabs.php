<?php
$sectionTabsMode = $sectionTabs['mode'] ?? 'links';
$sectionTabsIsList = $sectionTabsMode === 'tablist';
$sectionTabsIsGroup = $sectionTabsMode === 'group';
$sectionTabsTag = $sectionTabsIsGroup ? 'div' : 'nav';
$sectionTabsRole = $sectionTabsIsList ? ' role="tablist"' : ($sectionTabsIsGroup ? ' role="group"' : '');
$sectionTabsDataAttributes = static function (array $data): string {
    $attributes = '';
    foreach ($data as $key => $value) {
        if (preg_match('/\A[a-z][a-z0-9-]*\z/', (string) $key)) {
            $attributes .= ' data-' . $key . '="' . e($value) . '"';
        }
    }
    return $attributes;
};
?>
<<?= $sectionTabsTag ?> class="section-tabs"<?= $sectionTabsRole ?> aria-label="<?= e($sectionTabs['label']) ?>"<?= $sectionTabsDataAttributes($sectionTabs['data'] ?? []) ?><?= empty($sectionTabs['hidden']) ? '' : ' hidden' ?>>
  <?php foreach ($sectionTabs['items'] as $sectionTabKey => $sectionTab): ?>
    <?php $sectionTabIsCurrent = $sectionTabKey === $sectionTabs['current']; ?>
    <?php if ($sectionTabsIsList || $sectionTabsIsGroup): ?>
      <button type="button"<?= isset($sectionTab['id']) ? ' id="' . e($sectionTab['id']) . '"' : '' ?><?= $sectionTabsDataAttributes($sectionTab['data'] ?? []) ?>
        <?= $sectionTabsIsList ? 'role="tab" tabindex="' . ($sectionTabIsCurrent ? '0' : '-1') . '"' : '' ?>
        <?= $sectionTabsIsList ? 'aria-selected' : 'aria-pressed' ?>="<?= $sectionTabIsCurrent ? 'true' : 'false' ?>"
        aria-controls="<?= e($sectionTabs['controls']) ?>"><?= e($sectionTab['label']) ?></button>
    <?php else: ?>
      <a href="<?= e($sectionTab['href']) ?>"<?= $sectionTabIsCurrent ? ' aria-current="page"' : '' ?>><?= e($sectionTab['label']) ?></a>
    <?php endif; ?>
  <?php endforeach; ?>
</<?= $sectionTabsTag ?>>

<?php
declare(strict_types=1);
$statCards = [
    ['label' => '<img src=x onerror=alert(1)>', 'value' => '£15.30', 'icon' => '£', 'class' => 'panel', 'key' => 'cash', 'attrs' => ['data-safe' => '"quoted"', 'onclick' => 'bad()']],
    ['label' => 'Completed slots', 'value' => 33, 'suffix' => '/ 62'],
    ['label' => 'Overdue', 'value' => 2, 'key' => 'overdue', 'filter_key' => 'overdue', 'filter_subject' => 'readings'],
    ['tag' => 'span', 'label' => 'Annual allowance', 'value' => 28, 'detail_tag' => 'small', 'detail_attrs' => ['data-leave-renewal' => ''],
        'detail' => ['text' => 'Renews', 'datetime' => '2027-10-09', 'title' => '9 October 2027', 'label' => '9 Oct 2027']],
];
ob_start(); include dirname(__DIR__) . '/views/_compact-stats.php'; $html = ob_get_clean();
foreach (['&lt;img src=x', '£15.30', 'data-stat-value-key="cash"', 'data-safe="&quot;quoted&quot;"', '<small>/ 62</small>',
    'type="button"', 'data-stat-filter="overdue"', 'aria-pressed="false"', 'Show overdue readings (2)', 'datetime="2027-10-09"'] as $expected) {
    if (!str_contains($html, $expected)) throw new RuntimeException('Shared stats failed to preserve: ' . $expected);
}
if (str_contains($html, '<img') || str_contains($html, ' onclick=')) throw new RuntimeException('Shared stats must escape values and reject event attributes.');
echo "Shared stats renderer: values/labels, money, expected-count suffixes, filter semantics, existing data hooks, renewal dates and escaping passed.\n";

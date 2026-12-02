<?php
$statCards = [];
foreach (['total' => 'Assigned', 'to_read' => 'To read', 'due_soon' => 'Due soon', 'overdue' => 'Overdue', 'current' => 'Current', 'read' => 'Read once'] as $statKey => $statLabel) {
    $statCard = ['key' => $statKey, 'label' => $statLabel, 'label_tag' => 'span', 'value' => (int) ($trainingData['stats'][$statKey] ?? 0),
        'class' => 'training-stat training-stat-' . $statKey];
    if (in_array($statKey, ['due_soon', 'overdue'], true)) {
        $statCard['filter_key'] = $statKey;
        $statCard['filter_subject'] = 'readings';
        $statCard['attrs'] = ['data-live-key' => 'training-stat:' . $statKey];
    }
    $statCards[] = $statCard;
}
include __DIR__ . '/_compact-stats.php';

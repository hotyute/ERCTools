<?php $brewTrackerGroupLabel = $brewTrackerGroup === 'active' ? 'Active members' : 'Inactive members'; ?>
<div class="brew-tracker-scroll" role="region" tabindex="0" aria-label="<?= e($brewTrackerGroupLabel) ?>" data-live-key="brew-tracker-<?= e($brewTrackerGroup) ?>-grid">
  <div class="brew-tracker-grid">
    <div class="brew-tracker-person-head"><?= $brewTrackerGroup === 'active' ? 'Active members' : 'Member' ?></div>
    <?php foreach ($brew['periods'] as $period): ?>
      <div class="brew-tracker-month<?= !empty($period['is_current']) ? ' current' : '' ?>">
        <strong><?= e($period['label']) ?></strong><small><?= e($period['year']) ?></small>
      </div>
    <?php endforeach; ?>
    <?php foreach ($brewTrackerRows[$brewTrackerGroup] as $row): ?>
      <?php $member = $row['member']; ?>
      <div class="brew-tracker-person" data-live-key="brew-member-<?= e($member['id']) ?>">
        <span class="person-avatar" style="<?= e(hub_avatar_style($member)) ?>"><?= e(hub_initials($member)) ?></span>
        <span><strong><?= e($member['display_name']) ?></strong><small><?= $member['active'] ? e($brewMoney($member['monthly_due'])) . ' monthly' : 'Inactive' ?></small></span>
        <?php if (!empty($brew['can_manage'])): ?>
          <button type="button" data-brew-edit-member="<?= e($member['id']) ?>" aria-label="Edit <?= e($member['display_name']) ?>">•••</button>
        <?php endif; ?>
      </div>
      <?php foreach ($row['cells'] as $cell): ?>
        <?php
          $statusLabel = match ($cell['status']) {
              'paid' => 'Paid', 'partial' => $brewMoney($cell['remaining']) . ' due', 'overdue' => 'Overdue',
              'due' => 'Due', 'exempt' => 'Exempt', default => '—',
          };
          $cellDetail = $cell['status'] === 'paid' ? $brewMoney($cell['amount_paid']) : $cell['period'];
          $cellKey = 'brew-contribution-' . $member['id'] . '-' . $cell['period'];
        ?>
        <?php if (!empty($brew['can_manage']) && $cell['status'] !== 'not_applicable'): ?>
          <button class="brew-contribution-cell <?= e($cell['status']) ?>" data-live-key="<?= e($cellKey) ?>" type="button" data-brew-contribution data-member-id="<?= e($member['id']) ?>" data-member-name="<?= e($member['display_name']) ?>" data-period="<?= e($cell['period']) ?>" data-status="<?= e($cell['status']) ?>" data-due="<?= e($cell['amount_due']) ?>" data-paid="<?= e($cell['amount_paid']) ?>" data-paid-at="<?= e($cell['paid_at'] ?? '') ?>" data-notes="<?= e($cell['notes'] ?? '') ?>"><span><?= e($statusLabel) ?></span><small><?= e($cellDetail) ?></small></button>
        <?php else: ?>
          <div class="brew-contribution-cell <?= e($cell['status']) ?>" data-live-key="<?= e($cellKey) ?>"><span><?= e($statusLabel) ?></span><small><?= e($cellDetail) ?></small></div>
        <?php endif; ?>
      <?php endforeach; ?>
    <?php endforeach; ?>
  </div>
</div>

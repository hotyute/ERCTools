<div class="page-content admin-mode-overview">
  <?php if ($adminSections === []): ?>
    <div class="panel admin-mode-empty"><p>No sections are available in Admin Mode for this account.</p></div>
  <?php else: ?>
    <div class="admin-mode-directory">
      <?php foreach ($adminSections as $section): ?>
        <section class="panel admin-mode-section">
          <h2<?= $section['label_key'] ? ' data-site-edit-key="' . e($section['label_key']) . '"' : '' ?>><?= e($section['label']) ?></h2>
          <ul>
            <?php foreach ($section['items'] as $item): ?>
              <li>
                <a href="<?= e(hub_url($item['url'])) ?>" data-site-module-id="<?= e($item['id']) ?>">
                  <span class="admin-mode-section-icon" aria-hidden="true"><?= e($item['icon']) ?></span>
                  <span>
                    <strong data-site-edit-key="<?= e($item['label_key']) ?>"><?= e($item['label']) ?></strong>
                    <small data-site-edit-key="<?= e($item['description_key']) ?>"><?= e($item['description']) ?></small>
                  </span>
                  <span class="ui-chevron right" aria-hidden="true"></span>
                </a>
              </li>
            <?php endforeach; ?>
          </ul>
        </section>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>

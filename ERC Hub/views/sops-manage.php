<dialog class="overlay-dialog sop-dialog sop-admin-dialog" data-sop-admin data-can-manage="<?= !empty($user['can_manage_sops']) ? '1' : '0' ?>" aria-labelledby="sop-admin-title">
  <div class="sop-dialog-shell">
    <header class="dialog-head">
      <div>
        <span class="dialog-kicker">Training · Procedure Library</span>
        <h2 id="sop-admin-title">Manage SOPs</h2>
        <p><?= !empty($user['can_manage_sops']) ? 'Add procedures, change the library order, or restore archived entries.' : 'Add or edit active procedures.' ?></p>
      </div>
      <button class="dialog-close" type="button" aria-label="Close SOP management" data-dialog-close autofocus>×</button>
    </header>
    <div class="dialog-body sop-admin-body">
      <p class="sop-admin-error" data-admin-error role="alert" hidden></p>
      <section data-admin-list-panel aria-label="SOP catalogue">
        <div class="sop-admin-toolbar">
          <div class="sop-filters" role="group" aria-label="Catalogue view">
            <button type="button" data-admin-view="active" aria-pressed="true">Active <span data-admin-count="active"></span></button>
            <button type="button" data-admin-view="archived" aria-pressed="false" <?= empty($user['can_manage_sops']) ? 'hidden' : '' ?>>Archived <span data-admin-count="archived"></span></button>
          </div>
          <button class="button primary" type="button" data-admin-add>New SOP <span aria-hidden="true">+</span></button>
        </div>
        <p class="sop-admin-status" role="status" data-admin-status hidden></p>
        <ol class="sop-admin-list" data-admin-list></ol>
      </section>
      <form id="sop-admin-editor" class="form-grid sop-admin-editor" data-admin-editor hidden>
        <h3 data-admin-editor-title>New SOP</h3>
        <label>Title <input name="title" maxlength="160" required></label>
        <label>Topic
          <select name="topic" required>
            <?php foreach ($topics as $key => $label): ?>
              <option value="<?= e($key) ?>"><?= e($label) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label class="sop-admin-full">Google Slides Link
          <input name="url" type="url" maxlength="2048" required placeholder="https://docs.google.com/presentation/…">
          <small>Paste the deck’s sharing link or copy a link to a specific slide.</small>
        </label>
        <label class="stacked-field sop-admin-full">Summary <textarea name="summary" rows="3" maxlength="500" placeholder="What does this procedure cover?"></textarea></label>
      </form>
    </div>
    <footer class="dialog-foot sop-dialog-footer">
      <button class="button ghost" type="button" data-dialog-close data-admin-done>Done</button>
      <div class="sop-admin-editor-actions" data-admin-editor-actions hidden>
        <button class="button ghost" type="button" data-admin-back>Cancel</button>
        <button class="button primary" type="submit" form="sop-admin-editor" data-admin-save>Save SOP</button>
      </div>
    </footer>
  </div>
  <template data-admin-row>
    <li class="sop-admin-row">
      <span class="sop-admin-order" aria-hidden="true"></span>
      <div class="sop-admin-info">
        <strong data-row-title></strong>
        <span data-row-topic></span>
      </div>
      <div class="sop-admin-row-actions">
        <div class="sop-admin-order-actions" role="group">
          <button type="button" class="button ghost" data-row-action="up" aria-label="Move up">↑</button>
          <button type="button" class="button ghost" data-row-action="down" aria-label="Move down">↓</button>
        </div>
        <button type="button" class="button ghost" data-row-action="edit">Edit</button>
        <button type="button" class="button ghost" data-row-action="archive">Archive</button>
        <button type="button" class="button ghost" data-row-action="restore" hidden>Restore</button>
      </div>
    </li>
  </template>
</dialog>

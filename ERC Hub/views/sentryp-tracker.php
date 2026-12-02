<?php require_once dirname(__DIR__) . '/src/HubIcon.php'; ?>
<div class="page-content sentryp-page" data-sentryp-root data-live-module="sentryp-tracker" data-live-mode="event" data-live-revision="<?= e($liveRevision ?? 0) ?>">
  <section class="page-intro">
    <div><div class="sentryp-brand-heading"><img class="sentryp-logo" src="<?= e(hub_asset_url('sentryp-logo.png')) ?>" width="492" height="102" alt="SenTryp"><h2>Tracker</h2></div><p>Trip dates, tracking links and team contacts.</p><small class="live-status" data-live-status><i></i><span>Live updates on</span></small></div>
    <div class="page-intro-actions"><button class="button ghost" type="button" data-sentryp-codes>Abbreviations</button><?php if ($trackerData['can_edit']): ?><button class="button primary" type="button" data-sentryp-new>New trip +</button><?php endif; ?></div>
  </section>
  <section class="compact-stats compact-stats-five sentryp-stats" aria-label="Tracker summary" data-sentryp-stats>
    <?php $statCards = [];
    foreach (['total'=>['Trips','all'], 'in_progress'=>['In progress','in_progress'], 'upcoming'=>['Upcoming','upcoming'], 'to_close'=>['To close','to_close'], 'finished'=>['Finished','finished']] as $key=>[$label,$filter]) {
        $statCards[] = ['key'=>$key,'label'=>$label,'value'=>$trackerData['stats'][$key],'class'=>'panel sentryp-stat-'.$key,
            'filter_key'=>$filter,'filter_subject'=>'trips','attrs'=>['data-stat-label'=>$filter==='all'?'All':$label]];
    }
    include __DIR__ . '/_compact-stats.php'; ?>
  </section>
  <section class="panel sentryp-register">
    <div class="sentryp-toolbar">
      <nav class="module-month-nav sentryp-month-nav" aria-label="Tracker dates">
        <button class="month-step" type="button" data-sentryp-step="-1" aria-label="Previous month"><span class="ui-chevron left" aria-hidden="true"></span></button>
        <label class="module-month-picker"><input type="month" data-sentryp-month value="<?= e($trackerData['month'] === 'all' ? '' : $trackerData['month']) ?>" aria-label="Tracker month"></label>
        <button class="month-step" type="button" data-sentryp-step="1" aria-label="Next month"><span class="ui-chevron right" aria-hidden="true"></span></button>
        <button class="button ghost small" type="button" data-sentryp-all-dates aria-pressed="<?= $trackerData['month'] === 'all' ? 'true' : 'false' ?>">All dates</button>
      </nav>
      <div class="sentryp-filters"><label class="search-field"><span aria-hidden="true"><?= ERCHub\HubIcon::svg('magnifying-glass') ?></span><input type="search" placeholder="School, party or destination" aria-label="Search tracker" data-sentryp-search></label><label class="category-filter"><span class="sr-only">Trip status</span><select data-sentryp-filter aria-label="Trip status"><option value="all">All statuses</option><option value="in_progress">In progress</option><option value="upcoming">Upcoming</option><option value="to_close">To close</option><option value="finished">Finished</option></select></label><?php if ($trackerData['can_edit']): ?><label class="category-filter"><span class="sr-only">Active or deleted trips</span><select data-sentryp-archive-filter aria-label="Active or deleted trips"><option value="active" <?= !$trackerData['archived'] ? 'selected' : '' ?>>Active register</option><option value="archived" <?= $trackerData['archived'] ? 'selected' : '' ?>><?= $trackerData['can_manage'] ? 'Deleted entries' : 'My deleted entries' ?></option></select></label><?php endif; ?></div>
    </div>
    <p class="sentryp-result-count" data-sentryp-count role="status" aria-live="polite"></p>
    <div class="sentryp-list" data-sentryp-list></div>
  </section>
</div>
<?php if ($trackerData['can_edit']): ?>
<dialog class="overlay-dialog sentryp-dialog" data-sentryp-dialog aria-labelledby="sentryp-editor-title">
  <form class="dialog-shell" data-sentryp-form>
    <header class="dialog-head"><div><span class="dialog-kicker">SenTryp Tracker</span><h2 id="sentryp-editor-title" data-sentryp-editor-title>New trip</h2><p>Leave unknown times blank. Dates and times use the Hub’s Europe/London timezone.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close trip editor">×</button></header>
    <div class="dialog-body sentryp-form-body">
      <p class="sentryp-form-error" role="alert" data-sentryp-error hidden></p>
      <div class="form-grid two-columns">
        <label>School / party<input type="text" name="school_name" maxlength="240"></label><label>Group<input type="text" name="group_name" maxlength="240"></label>
        <label>Destination<input type="text" name="destination" maxlength="500"></label><label>Country<input type="text" name="country" maxlength="160" list="sentryp-country-options"></label>
        <label>Start date<input type="date" name="start_date" required></label><label>Leaving time<input type="time" name="start_time"></label>
        <label>Return date<input type="date" name="end_date" required></label><label>Return time<input type="time" name="end_time"></label>
        <label class="sentryp-full-width">SenTryp link<input type="url" name="tracking_url" maxlength="1500" placeholder="https://trip.sentryp.com/…"></label>
      </div>
      <details class="sentryp-form-section" data-sentryp-disclosure><summary>Team and contacts <i class="ui-chevron" aria-hidden="true"></i></summary><div><div class="form-grid sentryp-team-counts">
        <label>Number of staff<input type="number" name="staff_count" min="0" max="100000" step="1"></label>
        <label>Number of Boys<input type="number" name="boys_count" min="0" max="100000" step="1"></label>
        <label>Number of Girls<input type="number" name="girls_count" min="0" max="100000" step="1"></label>
        <p class="sentryp-recorded-students" data-sentryp-recorded-students hidden></p>
      </div>
        <section class="sentryp-contact-editor" aria-labelledby="sentryp-contacts-title">
          <h3 id="sentryp-contacts-title">Contacts</h3>
          <div class="sentryp-contact-rows" data-sentryp-contact-rows></div>
          <button class="inline-add-line" type="button" data-sentryp-contact-add><span aria-hidden="true">+</span> Add Contact</button>
          <template data-sentryp-contact-template>
            <div class="sentryp-contact-card" role="group" data-sentryp-contact-row>
              <div class="sentryp-contact-heading"><strong data-sentryp-contact-label></strong><button type="button" class="button ghost small danger-text" data-sentryp-contact-remove>Remove</button></div>
              <div class="sentryp-contact-fields">
                <label>Title<input type="text" maxlength="240" data-sentryp-contact-field="title"></label>
                <label>Name<input type="text" maxlength="240" data-sentryp-contact-field="name"></label>
                <label>Phone<input type="tel" maxlength="100" data-sentryp-contact-field="phone"></label>
                <label>Email<input type="email" maxlength="255" data-sentryp-contact-field="email"></label>
              </div>
              <label class="sentryp-contact-toggle"><input type="checkbox" data-sentryp-contact-field="out_of_hours"> Out of Hours</label>
              <div class="sentryp-contact-availability" data-sentryp-contact-availability hidden>
                <label class="sentryp-contact-toggle"><input type="checkbox" data-sentryp-contact-field="all_day"> All Day</label>
                <div class="sentryp-contact-times" data-sentryp-contact-times>
                  <label>From<input type="time" data-sentryp-contact-field="from_time"></label>
                  <label>To<input type="time" data-sentryp-contact-field="to_time"></label>
                </div>
              </div>
            </div>
          </template>
        </section>
      </div></details>
      <details class="sentryp-form-section" data-sentryp-disclosure><summary>Travel and emergency details <i class="ui-chevron" aria-hidden="true"></i></summary><div><div class="form-grid two-columns">
        <?php foreach ($trackerData['detail_fields'] as $field=>$label): ?><label><?= e($label) ?><textarea name="detail_<?= e($field) ?>" maxlength="2000" rows="2" data-sentryp-extra="<?= e($field) ?>"></textarea></label><?php endforeach; ?>
      </div></div></details>
      <label class="sentryp-notes">Notes<textarea name="notes" maxlength="6000" rows="3"></textarea></label>
      <label class="sentryp-finished-field"><input type="checkbox" name="finished"> Finished</label>
      <datalist id="sentryp-country-options"></datalist>
    </div>
    <footer class="dialog-foot"><span data-sentryp-source-label></span><div><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit" data-sentryp-save>Save trip</button></div></footer>
  </form>
</dialog>
<?php endif; ?>
<dialog class="overlay-dialog sentryp-codes-dialog" data-sentryp-codes-dialog aria-labelledby="sentryp-codes-title"><div class="dialog-shell">
  <header class="dialog-head"><div><span class="dialog-kicker">SenTryp</span><h2 id="sentryp-codes-title">Abbreviations</h2></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close abbreviations">×</button></header>
  <div class="dialog-body sentryp-codes-body"><div data-sentryp-code-list></div><?php if ($trackerData['can_manage']): ?><form class="sentryp-code-form" data-sentryp-code-new><label>Code<input name="code" maxlength="16" required></label><label>Description<input name="description" maxlength="500" required></label><button class="button primary small" type="submit">Add code +</button></form><?php endif; ?></div>
  <footer class="dialog-foot"><span></span><button class="button ghost" type="button" data-dialog-close>Close</button></footer>
</div></dialog>
<script type="application/json" id="sentryp-initial-data"><?= json_encode($trackerData, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR) ?></script>

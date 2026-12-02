<?php if ($logSelectionPart === 'toggle'): ?>
<button class="button ghost small log-selection-toggle" type="button" data-log-selection-toggle aria-expanded="false" aria-controls="<?= e($logSelection['prefix']) ?>-selection-bar"><svg width="16" height="16" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><rect x="2.5" y="2.5" width="15" height="15" rx="3"/><path d="m6 10 3 3 5-6"/></svg><span>Select</span></button>
<?php elseif ($logSelectionPart === 'checkbox'): ?>
<label class="log-select-control" data-log-selection-control hidden><input type="checkbox" value="<?= e($logSelectionRow['id']) ?>" data-log-selection-checkbox aria-label="Select <?= e($logSelectionRow['reference']) ?>"></label>
<?php elseif ($logSelectionPart === 'toolbar'): ?>
<div class="log-selection-panel" id="<?= e($logSelection['prefix']) ?>-selection-bar" data-log-selection-panel hidden>
  <div class="log-selection-bar" role="group" aria-label="Log selection actions">
    <label class="log-select-all"><input type="checkbox" data-log-selection-all aria-label="Select all entries shown by the current filters"><span>Select all</span></label>
    <span class="log-selection-count" data-log-selection-count role="status" aria-live="polite">0 selected</span>
    <button class="text-button" type="button" data-log-selection-clear disabled>Clear</button>
    <span class="log-selection-actions">
      <?php if ($logSelection['deleted']): ?><button class="button primary small" type="button" data-log-selection-action="restore" disabled>Restore selected</button>
      <?php else: ?>
        <?php if ($logSelection['can_update']): ?><button class="button ghost small" type="button" data-log-selection-edit disabled><?= $logSelection['prefix']==='call'?'Follow-up':'Progress' ?></button><?php endif; ?>
        <?php if ($logSelection['can_delete']): ?><button class="button danger small" type="button" data-log-selection-action="delete" disabled>Delete selected</button><?php endif; ?>
      <?php endif; ?>
      <a class="button ghost small button-link" data-log-selection-print target="_blank" rel="noopener noreferrer" aria-disabled="true" tabindex="-1">Print selected</a>
      <?php if ($logSelection['can_delete']): ?><a class="text-button" href="<?= e(hub_url($logSelection['path'].'?'.http_build_query(['month'=>$logSelection['month'],'deleted'=>$logSelection['deleted']?'0':'1','select'=>'1']))) ?>"><?= $logSelection['deleted']?'Active entries':'Deleted entries' ?></a><?php endif; ?>
    </span>
    <small>Shown entries only</small>
  </div>
</div>
<?php elseif ($logSelectionPart === 'dialog'): ?>
<script type="application/json" data-log-selection-config><?= json_encode($logSelection,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR) ?></script>
<?php if ($logSelection['can_update'] && !$logSelection['deleted']): ?>
<dialog class="overlay-dialog log-selection-dialog" data-log-selection-dialog aria-labelledby="log-selection-title"><form data-log-selection-form>
  <header class="dialog-head"><div><span class="dialog-kicker">SELECTED ENTRIES</span><h2 id="log-selection-title"><?= $logSelection['prefix']==='call'?'Update follow-up':'Update progress' ?></h2><p data-log-selection-context>Only fields you choose below will be changed.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close selection update">×</button></header>
  <div class="dialog-body log-selection-body">
    <p class="log-selection-error" role="alert" data-log-selection-error hidden></p>
    <div class="form-grid <?= $logSelection['prefix']==='call'?'three':'two' ?>-columns no-margin">
      <label>Status<select name="status"><option value="keep">Leave unchanged</option><?php foreach ($logSelection['statuses'] as $code=>$label): ?><option value="<?= e($code) ?>"><?= e($label) ?></option><?php endforeach; ?></select></label>
      <label>Priority<select name="priority"><option value="keep">Leave unchanged</option><?php foreach ($logSelection['priorities'] as $code=>$label): ?><option value="<?= e($code) ?>"><?= e($label) ?></option><?php endforeach; ?></select></label>
      <?php if ($logSelection['prefix']==='call'): ?><label>Owner<select name="assigned_to_user_id"><option value="keep">Leave unchanged</option><option value="">Unassigned</option><?php foreach ($logSelection['users'] as $person): ?><option value="<?= e($person['id']) ?>"><?= e($person['display_name'] ?: $person['username']) ?></option><?php endforeach; ?></select></label><?php endif; ?>
    </div>
    <?php if ($logSelection['prefix']==='call'): ?>
    <div class="form-grid two-columns"><label>Action required<select name="action_required"><option value="keep">Leave unchanged</option><option value="1">Required</option><option value="0">Not required</option></select></label><label>Follow-up date<select name="follow_up_mode" data-log-selection-due-mode><option value="keep">Leave unchanged</option><option value="set">Set date and time</option><option value="clear">Clear due date</option></select></label></div>
    <div data-log-selection-due hidden><label class="stacked-field">Follow-up due<input type="datetime-local" name="follow_up_at"></label></div>
    <label class="stacked-field">Outcome<textarea name="outcome" maxlength="5000" rows="3" placeholder="Applied to every selected call. Add an outcome when completing calls."></textarea></label>
    <?php else: ?>
    <div data-log-selection-resolution hidden><label class="stacked-field">Resolution note<textarea name="resolution_note" maxlength="5000" rows="3" placeholder="Applied to every selected entry. Required for Resolved or Closed."></textarea></label></div>
    <?php endif; ?>
    <p class="log-selection-help">Each entry keeps its own history. All selected entries must be eligible, otherwise nothing will be changed.</p>
  </div>
  <footer class="dialog-foot"><span data-log-selection-form-count></span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit">Apply to selected</button></footer>
</form></dialog>
<?php endif; ?>
<?php endif; ?>

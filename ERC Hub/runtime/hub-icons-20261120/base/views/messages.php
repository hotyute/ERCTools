<?php
$conversations = $messageData['conversations'] ?? [];
$recipients = $messageData['users'] ?? [];
$canStartMessages = ERCHub\ObserverAccess::canMessageAction($user, 'start');
$canSendMessages = ERCHub\ObserverAccess::canMessageAction($user, 'send');
$canEditMessages = ERCHub\ObserverAccess::canMessageAction($user, 'edit');
$canDeleteMessages = ERCHub\ObserverAccess::canMessageAction($user, 'delete');
$isMessageAdmin = ($user['position'] ?? '') === 'Administrator';
$groupsOnApproval = !empty($messageData['group_creation']['requests_enabled']);
$messageAdminCount = count($messageData['group_requests'] ?? []) + (int) ($messageData['open_report_count'] ?? 0);
$imageSettings = is_array($messageData['image_settings'] ?? null) ? $messageData['image_settings'] : [];
$imageUploadsEnabled = !array_key_exists('enabled', $imageSettings) || !empty($imageSettings['enabled']);
$imageMaxBytes = max(1, (int) ($imageSettings['max_bytes'] ?? (5 * 1024 * 1024)));
$imageMaxMegabytes = rtrim(rtrim(number_format($imageMaxBytes / (1024 * 1024), 1, '.', ''), '0'), '.');
$imageMaxFiles = max(1, min(10, (int) ($imageSettings['max_files'] ?? 10)));
$imageLifetimeSeconds = max(60, (int) ($imageSettings['lifetime_seconds'] ?? (2 * 24 * 60 * 60)));
$imageExpiryLabel = $imageLifetimeSeconds % 86400 === 0
    ? (($imageLifetimeSeconds / 86400) . ' day' . ($imageLifetimeSeconds === 86400 ? '' : 's'))
    : (($imageLifetimeSeconds / 3600) . ' hour' . ($imageLifetimeSeconds === 3600 ? '' : 's'));
$messageState = json_encode(
    [
        'conversations' => $conversations,
        'users' => $recipients,
        'unread_count' => (int) ($messageData['unread_count'] ?? 0),
        'current_user_id' => (int) $user['id'],
        'initial_conversation_id' => (int) $initialConversationId,
        'image_settings' => $imageSettings,
        'link_previews_enabled' => !empty($messageData['link_previews_enabled']),
        'action_settings' => $messageData['action_settings'] ?? [],
        'group_creation' => $messageData['group_creation'] ?? ['requests_enabled' => false],
        'group_requests' => $messageData['group_requests'] ?? [],
        'open_report_count' => (int) ($messageData['open_report_count'] ?? 0),
    ],
    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP
);
$conversationTime = static function (?string $value): string {
    if (!$value) {
        return '';
    }
    try {
        $date = new DateTimeImmutable($value);
        $today = new DateTimeImmutable('today');
        return $date->format('Y-m-d') === $today->format('Y-m-d')
            ? $date->format('H:i')
            : $date->format('j M');
    } catch (Throwable) {
        return '';
    }
};
?>
<div class="page-content messages-page" data-messages-root data-live-module="<?= e($messageLiveChannel ?? ('messages-' . (int) $user['id'])) ?>" data-live-mode="event" data-live-revision="<?= e($liveRevision ?? 0) ?>" data-user-id="<?= e($user['id']) ?>" data-initial-conversation="<?= e($initialConversationId) ?>" data-message-can-start="<?= $canStartMessages ? '1' : '0' ?>" data-message-can-send="<?= $canSendMessages ? '1' : '0' ?>" data-message-can-edit="<?= $canEditMessages ? '1' : '0' ?>" data-message-can-delete="<?= $canDeleteMessages ? '1' : '0' ?>" data-message-admin="<?= $isMessageAdmin ? '1' : '0' ?>">
  <template data-message-state><?= e($messageState) ?></template>

  <section class="page-intro messages-intro">
    <div><span class="status-pill"><i></i>Private Conversations</span><h2 data-site-edit-key="messages.heading">Messages</h2><p data-site-edit-key="messages.introduction">Private messages and group chats. Only conversation members can open them.</p><span class="live-sync-status module-live-status connecting" data-live-status role="status"><i></i><span>Connecting live…</span></span></div>
    <span class="message-intro-actions">
      <?php if ($isMessageAdmin): ?><button class="button ghost message-admin-button" type="button" data-open-message-admin aria-haspopup="dialog" aria-controls="message-admin-dialog"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="m12 3 8 3v5c0 5-4 8-8 10-4-2-8-5-8-10V6l8-3Z"/><path d="m8 12 3 3 5-6"/></svg>Admin <b class="message-group-request-count" data-message-admin-count <?= !$messageAdminCount ? 'hidden' : '' ?>><?= e($messageAdminCount) ?></b></button>
      <?php else: ?><button class="button ghost" type="button" data-open-group-requests <?= empty($messageData['group_requests']) ? 'hidden' : '' ?>>My Group Requests <b class="message-group-request-count" data-group-request-count><?= count($messageData['group_requests'] ?? []) ?></b></button><?php endif; ?>
      <?php if ($canStartMessages && $canSendMessages): ?><button class="button ghost" type="button" data-new-group <?= !$isMessageAdmin && !$groupsOnApproval ? 'hidden' : '' ?>><span class="message-action-label"><?= $isMessageAdmin ? 'New Group' : 'Request Group' ?></span><span class="message-action-plus" aria-hidden="true">+</span></button><?php endif; ?>
      <?php if ($canStartMessages): ?><button class="button primary" type="button" data-new-message><span class="message-action-label">New Message</span><span class="message-action-plus" aria-hidden="true">+</span></button><?php endif; ?>
    </span>
  </section>

  <section class="panel message-workspace" aria-label="Private messages">
    <aside class="conversation-rail" aria-label="Conversations">
      <header class="conversation-rail-head">
        <span><span class="eyebrow">YOUR INBOX</span><strong>Conversations</strong></span>
        <b data-inbox-unread <?= empty($messageData['unread_count']) ? 'hidden' : '' ?>><?= e(min(99, (int) ($messageData['unread_count'] ?? 0))) ?></b>
      </header>
      <label class="message-search"><span aria-hidden="true">⌕</span><input type="search" placeholder="Find a conversation" autocomplete="off" data-conversation-search data-live-preserve="message-search"></label>
      <nav class="conversation-list" data-conversation-list aria-label="Private Conversations">
        <?php foreach ($conversations as $index => $conversation): ?>
          <?php
            $otherPerson = [
                'initials' => $conversation['other_initials'] ?? '',
                'display_name' => $conversation['other_name'] ?? '',
                'username' => $conversation['other_username'] ?? '',
                'id' => $conversation['other_user_id'] ?? null,
                'avatar_colour' => $conversation['other_avatar_colour'] ?? '',
            ];
            $searchText = mb_strtolower(implode(' ', [
                $conversation['other_name'] ?? '',
                $conversation['other_username'] ?? '',
                $conversation['other_position'] ?? '',
                $conversation['last_message'] ?? '',
            ]));
            $isActive = (int) $conversation['id'] === (int) $initialConversationId;
          ?>
          <a class="conversation-row<?= $isActive ? ' active' : '' ?><?= !empty($conversation['unread_count']) ? ' unread' : '' ?>" href="<?= e(hub_url('/messages?conversation=' . (int) $conversation['id'])) ?>" data-conversation-row data-conversation-id="<?= e($conversation['id']) ?>" data-search="<?= e($searchText) ?>">
            <span class="message-avatar-presence"><span class="person-avatar" style="<?= e(hub_avatar_style($otherPerson)) ?>"><?= e(hub_initials($otherPerson)) ?></span><span class="message-online-dot<?= !empty($conversation['other_online']) ? ' online' : '' ?>" data-message-online-dot data-online="<?= !empty($conversation['other_online']) ? '1' : '0' ?>" role="img" aria-label="<?= !empty($conversation['other_online']) ? 'Online' : 'Offline' ?>" title="<?= !empty($conversation['other_online']) ? 'Online' : 'Offline' ?>"></span></span>
            <span class="conversation-row-copy"><span><strong><?= e($conversation['other_name']) ?></strong><time datetime="<?= e($conversation['last_message_at'] ?? '') ?>"><?= e($conversationTime($conversation['last_message_at'] ?? null)) ?></time></span><small><?= (int) ($conversation['last_sender_user_id'] ?? 0) === (int) $user['id'] ? '<em>You:</em> ' : '' ?><?= !empty($conversation['history_cleared']) ? 'Chat cleared' : (!empty($conversation['last_message_deleted']) ? 'Message deleted' : e($conversation['last_message'] ?: 'Conversation started')) ?></small></span>
            <b <?= empty($conversation['unread_count']) ? 'hidden' : '' ?>><?= e(min(99, (int) ($conversation['unread_count'] ?? 0))) ?></b>
          </a>
        <?php endforeach; ?>
        <div class="message-list-empty" data-conversation-empty <?= $conversations !== [] ? 'hidden' : '' ?>><span>✉</span><strong>No conversations yet</strong><small><?= $canStartMessages ? 'Start a private message with a colleague.' : 'Conversations you are part of will appear here.' ?></small><?php if ($canStartMessages): ?><button class="text-button" type="button" data-empty-compose>Write a message</button><?php endif; ?></div>
        <div class="message-list-empty compact" data-conversation-filter-empty hidden><span>⌕</span><strong>No matches</strong><small>Try another name or word.</small></div>
      </nav>
    </aside>

    <section class="message-thread" data-message-thread aria-live="polite">
      <div class="message-thread-tools" data-message-thread-tools>
      <header class="message-thread-head" data-thread-head hidden>
        <button class="message-mobile-back" type="button" data-thread-back aria-label="Back to conversations">‹</button>
        <span class="message-avatar-presence"><span class="person-avatar" data-thread-avatar>—</span><span class="message-online-dot" data-thread-online role="img" aria-label="Offline"></span></span>
        <span class="message-thread-person"><strong data-thread-name>Conversation</strong><small><span data-thread-position></span><i aria-hidden="true"></i><span data-thread-presence>Private Conversation</span></small></span>
        <span class="message-thread-actions">
          <?php if ($canSendMessages || $canDeleteMessages): ?><button class="message-thread-action" type="button" data-message-selection-toggle aria-expanded="false" aria-controls="message-selection-toolbar"><svg class="message-group-avatar" aria-hidden="true" viewBox="0 0 24 24"><rect x="3" y="3" width="18" height="18" rx="3"/><path d="m7 12 3 3 7-7"/></svg> <span class="message-thread-action-label">Select</span></button><?php endif; ?>
          <button class="message-thread-action" type="button" data-thread-group aria-label="Group Details" title="Group Details" hidden><svg class="message-group-avatar" aria-hidden="true" viewBox="0 0 24 24"><circle cx="9" cy="8" r="3"/><path d="M3 20v-2a6 6 0 0 1 12 0v2M16 5a3 3 0 0 1 0 6m2 3a5 5 0 0 1 3 4v2"/></svg> <span class="message-thread-action-label">Group</span></button>
          <button class="message-thread-action danger" type="button" data-thread-block aria-label="Block this person"><span aria-hidden="true">⊘</span> <span class="message-thread-action-label" data-thread-block-label>Block</span></button>
          <?php if ($canDeleteMessages): ?><button class="message-thread-action" type="button" data-thread-clear aria-label="Clear Chat" title="Clear Chat"><span aria-hidden="true">⌫</span> <span class="message-thread-action-label">Clear Chat</span></button>
          <button class="message-thread-action danger" type="button" data-thread-delete aria-label="Delete Chat" title="Delete Chat"><span aria-hidden="true">×</span> <span class="message-thread-action-label">Delete Chat</span></button><?php endif; ?>
        </span>
      </header>
      <?php if ($canSendMessages || $canDeleteMessages): ?><div class="message-selection-toolbar" id="message-selection-toolbar" data-message-selection-panel hidden>
        <label class="message-selection-all"><input type="checkbox" data-message-selection-all> Select all</label>
        <?php if ($canDeleteMessages): ?><button class="message-thread-action" type="button" data-message-selection-mine>My messages</button><?php endif; ?>
        <span class="message-selection-count" data-message-selection-count role="status" aria-live="polite">0 selected</span>
        <button class="message-thread-action" type="button" data-message-selection-clear>Clear</button>
        <?php if ($canSendMessages): ?><button class="message-thread-action" type="button" data-message-selection-forward>↪ Forward</button><?php endif; ?>
        <?php if ($canDeleteMessages): ?><button class="message-thread-action danger" type="button" data-message-selection-delete>Delete</button><?php endif; ?>
        <small data-message-selection-hint>Selection applies to messages currently loaded in this chat.</small>
      </div><?php endif; ?>
      </div>
      <div class="message-thread-body" data-thread-messages>
        <?php if ((int) $initialConversationId > 0): ?>
          <div class="message-thread-state"><span class="message-spinner"></span><strong>Opening conversation…</strong><small>Your private messages are loading.</small></div>
        <?php else: ?>
          <div class="message-thread-state"><span>✉</span><strong>Your private inbox</strong><small><?= $canStartMessages ? 'Select a conversation or write a new message.' : 'Select a conversation to read its messages.' ?></small><?php if ($canStartMessages): ?><button class="button ghost" type="button" data-thread-compose>Start a conversation</button><?php endif; ?></div>
        <?php endif; ?>
      </div>
      <?php if ($canSendMessages || $canEditMessages): ?><form class="message-composer" data-message-composer hidden>
        <input type="hidden" name="MAX_FILE_SIZE" value="<?= e($imageMaxBytes) ?>">
        <div class="message-reply-draft" data-message-reply-draft hidden>
          <span class="message-reply-draft-icon" aria-hidden="true">↩</span>
          <span class="message-reply-draft-copy"><strong>Replying to <b data-message-reply-name></b></strong><small data-message-reply-body></small></span>
          <button type="button" data-message-reply-cancel aria-label="Cancel reply">×</button>
        </div>
        <div class="message-edit-draft" data-message-edit-draft hidden>
          <span class="message-edit-draft-icon" aria-hidden="true">✎</span>
          <span class="message-edit-draft-copy"><strong>Editing message</strong><small data-message-edit-body></small></span>
          <button type="button" data-message-edit-cancel aria-label="Cancel editing">×</button>
        </div>
        <div class="message-attachment-drafts" data-message-image-draft role="list" aria-label="Selected attachments" hidden></div>
        <div class="message-composer-main">
          <label class="message-image-add" title="Attach files (maximum <?= e($imageMaxMegabytes) ?> MB each, 30 MB total)" <?= $imageUploadsEnabled && $canSendMessages ? '' : 'hidden' ?>><input type="file" name="attachments[]" multiple accept=".jpg,.jpeg,.png,.gif,.webp,.mp3,.m4a,.ogg,.wav,.mp4,.webm,.ogv,.pdf,.txt,.csv,.rtf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.odt,.ods,.odp" data-message-image><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m20.5 11.5-8.7 8.7a5 5 0 0 1-7.1-7.1L14.1 3.7a3.5 3.5 0 0 1 5 5L9.7 18a2 2 0 0 1-2.8-2.8l8.3-8.3"/></svg><span class="sr-only">Attach files</span></label>
          <label class="message-text-field"><span class="sr-only">Message</span><textarea name="message" rows="1" maxlength="4000" placeholder="Write a private message…" data-message-input data-live-preserve="message-draft"></textarea></label>
          <button class="button primary" type="submit" data-message-send>Send <span aria-hidden="true">→</span></button>
        </div>
        <span class="message-composer-hint"><?= $canSendMessages ? 'Enter to send · Shift+Enter for a new line' : 'Enter to save your edit · Shift+Enter for a new line' ?><?= $canSendMessages ? ($imageUploadsEnabled ? ' · Paste a copied picture or file · Attachments expire after ' . e($imageExpiryLabel) : ' · Attachments disabled') : '' ?></span>
      </form><?php endif; ?>
      <div class="message-recipient-inactive" data-recipient-inactive hidden><span>i</span><p>New messages cannot be sent to this account right now. Existing messages remain available.</p></div>
    </section>
  </section>
</div>

<?php if (!$isMessageAdmin): ?><dialog class="overlay-dialog message-group-requests-dialog" data-group-requests-dialog aria-labelledby="message-group-requests-title">
  <header class="dialog-head"><div><span class="dialog-kicker">GROUP APPROVAL</span><h2 id="message-group-requests-title">My Group Requests</h2><p>Your requests are listed here until an Administrator approves or declines them.</p></div><button class="dialog-close" type="button" data-group-requests-close aria-label="Close">×</button></header>
  <div class="dialog-body" data-group-request-list aria-live="polite"></div>
  <footer class="dialog-foot"><span></span><button class="button ghost" type="button" data-group-requests-close>Close</button></footer>
</dialog><?php endif; ?>

<?php if ($canSendMessages): ?><dialog class="overlay-dialog message-compose-dialog" data-compose-dialog aria-labelledby="compose-dialog-title">
  <form data-compose-form>
    <input type="hidden" name="MAX_FILE_SIZE" value="<?= e($imageMaxBytes) ?>">
    <header class="dialog-head"><div><span class="dialog-kicker">PRIVATE CONVERSATION</span><h2 id="compose-dialog-title">New message</h2><p data-compose-description>Choose one or more people. Each receives a separate private message; replies and other recipients stay private.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body message-compose-body">
      <label class="stacked-field" data-compose-mode-field>Send As<select name="mode" data-compose-mode><option value="separate">Separate Private Chats</option><option value="group" <?= !$isMessageAdmin && !$groupsOnApproval ? 'disabled hidden' : '' ?>><?= $isMessageAdmin ? 'Group Chat — Shared Replies' : 'Group Request — Approval Required' ?></option></select></label>
      <label class="stacked-field" data-compose-group-field hidden>Group Name<input type="text" name="group_name" maxlength="100" autocomplete="off" data-compose-group-name></label>
      <aside class="message-forward-preview" data-forward-preview hidden><strong>Forwarded message</strong><p data-forward-excerpt></p><small>Only this message is copied, not the conversation or its members.</small></aside>
      <fieldset class="message-recipient-list message-forward-targets" data-forward-targets hidden><legend>Existing conversations</legend><div class="message-recipient-list" data-forward-conversations></div></fieldset>
      <div data-compose-people>
      <label class="message-recipient-search"><span aria-hidden="true">⌕</span><input type="search" placeholder="Search by name, username or position" autocomplete="off" data-recipient-search></label>
      <div class="message-recipient-toolbar"><span data-recipient-total aria-live="polite">0 selected</span><button class="text-button" type="button" data-recipient-clear hidden>Clear selection</button></div>
      <fieldset class="message-recipient-list" data-recipient-list>
        <legend class="sr-only">Recipients</legend>
        <?php foreach ($recipients as $index => $recipient): ?>
          <?php
            $recipientName = trim((string) (($recipient['display_name'] ?? '') ?: ($recipient['username'] ?? '')));
            $recipientSearch = mb_strtolower(implode(' ', [$recipientName, $recipient['username'] ?? '', $recipient['position'] ?? '']));
          ?>
          <label data-recipient-option data-search="<?= e($recipientSearch) ?>">
            <input type="checkbox" name="recipient_user_ids[]" value="<?= e($recipient['id']) ?>">
            <span class="message-radio-check">✓</span>
            <span class="person-avatar" style="<?= e(hub_avatar_style($recipient)) ?>"><?= e(hub_initials($recipient)) ?></span>
            <span><strong><?= e($recipientName) ?></strong><small class="message-recipient-meta"><span class="message-recipient-account">@<?= e($recipient['username']) ?> · <?= e($recipient['position']) ?></span><span class="message-recipient-status<?= !empty($recipient['online']) ? ' online' : '' ?>" data-recipient-presence="<?= e($recipient['id']) ?>"><span class="message-online-dot<?= !empty($recipient['online']) ? ' online' : '' ?>" data-message-online-dot data-online="<?= !empty($recipient['online']) ? '1' : '0' ?>" aria-hidden="true"></span><span data-online-label><?= !empty($recipient['online']) ? 'Online' : 'Offline' ?></span></span></small></span>
          </label>
        <?php endforeach; ?>
        <div class="message-list-empty compact" data-recipient-empty <?= $recipients !== [] ? 'hidden' : '' ?>><span>◎</span><strong>No other active accounts</strong><small>A conversation needs another active ERC Hub user.</small></div>
        <div class="message-list-empty compact" data-recipient-filter-empty hidden><span>⌕</span><strong>No matching people</strong><small>Try another name or position.</small></div>
      </fieldset>
      </div>
      <label class="stacked-field" data-compose-message-field>Message <em>optional with an attachment</em><textarea name="message" maxlength="4000" placeholder="Write your first message…" data-compose-message></textarea><small><span data-compose-count>0</span> / 4,000</small></label>
      <div class="message-compose-image-control" data-compose-attachments>
        <label class="button ghost" <?= $imageUploadsEnabled ? '' : 'hidden' ?>><input type="file" name="attachments[]" multiple accept=".jpg,.jpeg,.png,.gif,.webp,.mp3,.m4a,.ogg,.wav,.mp4,.webm,.ogv,.pdf,.txt,.csv,.rtf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.odt,.ods,.odp" data-compose-image><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m20.5 11.5-8.7 8.7a5 5 0 0 1-7.1-7.1L14.1 3.7a3.5 3.5 0 0 1 5 5L9.7 18a2 2 0 0 1-2.8-2.8l8.3-8.3"/></svg> Add files</label>
        <div class="message-attachment-drafts" data-compose-image-draft role="list" aria-label="Selected attachments" hidden></div>
      </div>
      <aside class="form-information" data-compose-information><span>i</span><p><?= $imageUploadsEnabled ? 'Attach or paste up to ' . e($imageMaxFiles) . ' files: ' . e($imageMaxMegabytes) . ' MB each, 30 MB total. Only conversation members can access attachments. They are permanently removed after ' . e($imageExpiryLabel) . '.' : 'Private message attachments are currently disabled by an Administrator.' ?></p></aside>
    </div>
    <footer class="dialog-foot"><span data-compose-selection>Choose recipients</span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit" data-compose-submit disabled>Send message</button></footer>
  </form>
</dialog><?php endif; ?>

<dialog class="overlay-dialog message-group-dialog" data-group-dialog aria-labelledby="message-group-title">
  <form data-group-form>
    <header class="dialog-head"><div><span class="dialog-kicker">GROUP CONVERSATION</span><h2 id="message-group-title">Group Details</h2><p>Members share replies and attachments. New members only see messages sent after they join.</p></div><button class="dialog-close" type="button" data-group-close aria-label="Close">×</button></header>
    <div class="dialog-body message-compose-body">
      <label class="stacked-field">Group name<input maxlength="100" required data-group-name></label>
      <p class="message-group-help" data-group-help></p>
      <?php if ($isMessageAdmin): ?><div class="message-group-admin-fields" data-group-admin-fields hidden>
        <label class="stacked-field">Group Owner<select data-group-owner aria-label="Group Owner"></select></label>
        <button class="button small ghost" type="button" data-group-reload>Reload Latest Details</button>
      </div><?php endif; ?>
      <label class="message-recipient-search"><span aria-hidden="true">⌕</span><input type="search" placeholder="Find a member" data-group-search></label>
      <fieldset class="message-recipient-list" data-group-members><legend class="sr-only">Group members</legend></fieldset>
      <p class="message-group-help" data-group-leave-help>Leaving removes your access to this group. If the owner leaves, ownership passes to a remaining member.</p>
      <button class="button ghost danger message-group-end" type="button" data-group-end hidden>Close group for everyone</button>
      <?php if ($isMessageAdmin): ?><button class="button primary" type="button" data-group-reopen hidden>Reopen Group</button>
      <details class="message-group-delete" data-group-delete-section hidden>
        <summary>Permanent Delete</summary>
        <div data-group-delete-body>
          <p>This permanently removes the group, all its messages and its attachments for everyone. It cannot be undone. Copies already forwarded to other chats are not removed.</p>
          <label class="stacked-field">Type the Exact Group Name<input autocomplete="off" data-group-delete-name></label>
          <button class="button ghost danger" type="button" data-group-delete disabled>Permanently Delete Group</button>
        </div>
      </details><?php endif; ?>
    </div>
    <footer class="dialog-foot"><button class="button ghost danger" type="button" data-group-leave>Leave group</button><span></span><button class="button ghost" type="button" data-group-close>Close</button><button class="button primary" type="submit" data-group-save>Save group</button></footer>
  </form>
</dialog>

<dialog class="overlay-dialog message-report-dialog" data-report-dialog aria-labelledby="report-dialog-title">
  <form data-report-form>
    <header class="dialog-head"><div><span class="dialog-kicker">PRIVATE MESSAGE</span><h2 id="report-dialog-title">Report message</h2><p>An Administrator will review only the message you report and your reason, not the full conversation.</p></div><button class="dialog-close" type="button" data-report-close aria-label="Close">×</button></header>
    <div class="dialog-body message-report-body">
      <blockquote data-report-excerpt></blockquote>
      <label class="stacked-field">What concerns you? <textarea name="reason" minlength="3" maxlength="1000" rows="4" required placeholder="Briefly explain why this message should be reviewed" data-report-reason></textarea></label>
    </div>
    <footer class="dialog-foot"><span></span><button class="button ghost" type="button" data-report-close>Cancel</button><button class="button primary" type="submit" data-report-submit>Send report</button></footer>
  </form>
</dialog>

<?php if ($isMessageAdmin): ?><dialog class="overlay-dialog message-admin-dialog" id="message-admin-dialog" data-message-admin-dialog aria-labelledby="message-admin-title">
  <header class="dialog-head"><div><span class="dialog-kicker">PRIVATE MESSAGES</span><h2 id="message-admin-title">Private Messages Admin</h2><p>Review requests, manage groups and review reported messages.</p></div><svg class="message-admin-head-art" viewBox="0 0 100 100" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M65 26h13a9 9 0 0 1 9 9v28a9 9 0 0 1-9 9h-5v13L57 72H41a9 9 0 0 1-9-9v-5"/><path d="M15 15h43a9 9 0 0 1 9 9v23a9 9 0 0 1-9 9H40L23 69V56h-8a9 9 0 0 1-9-9V24a9 9 0 0 1 9-9Z"/><path d="M20 29h32M20 41h22"/></svg><button class="dialog-close" type="button" data-message-admin-close aria-label="Close">×</button></header>
  <nav class="message-admin-tabs" role="tablist" aria-label="Private Messages Admin">
    <button type="button" class="is-active" role="tab" id="message-admin-group-requests-tab" data-message-admin-tab="group-requests" aria-selected="true" aria-controls="message-admin-group-requests-panel">Group Requests <b class="message-group-request-count" data-group-request-count <?= empty($messageData['group_requests']) ? 'hidden' : '' ?>><?= count($messageData['group_requests'] ?? []) ?></b></button>
    <button type="button" role="tab" id="message-admin-groups-tab" data-message-admin-tab="groups" aria-selected="false" aria-controls="message-admin-groups-panel" tabindex="-1">Groups</button>
    <button type="button" role="tab" id="message-admin-reports-tab" data-message-admin-tab="reports" aria-selected="false" aria-controls="message-admin-reports-panel" tabindex="-1">Reports <b class="message-group-request-count" data-open-report-count <?= empty($messageData['open_report_count']) ? 'hidden' : '' ?>><?= e((int) ($messageData['open_report_count'] ?? 0)) ?></b></button>
  </nav>
  <div class="dialog-body message-admin-body">
    <section class="message-admin-panel" id="message-admin-group-requests-panel" data-message-admin-panel="group-requests" role="tabpanel" aria-labelledby="message-admin-group-requests-tab" tabindex="0">
      <p class="message-admin-panel-help">Review the proposed name and members. Approving creates the group and notifies its members.</p>
      <div data-group-request-list aria-live="polite"></div>
    </section>
    <section class="message-admin-panel" id="message-admin-groups-panel" data-message-admin-panel="groups" role="tabpanel" aria-labelledby="message-admin-groups-tab" tabindex="0" hidden>
      <p class="message-admin-panel-help">Manage names, members and owners, or close, reopen and permanently delete groups. Messages stay private unless you are a member.</p>
      <div class="message-admin-group-filters">
        <label class="message-recipient-search"><span aria-hidden="true">⌕</span><input type="search" placeholder="Find a Group, Owner or Member" aria-label="Find a Group" data-admin-group-search></label>
        <select aria-label="Group Status" data-admin-group-status><option value="active">Active Groups</option><option value="closed">Closed Groups</option><option value="all">All Groups</option></select>
      </div>
      <p class="message-group-help" data-admin-group-total aria-live="polite"></p>
      <div class="message-admin-group-list" data-admin-group-list aria-live="polite"></div>
    </section>
    <section class="message-admin-panel" id="message-admin-reports-panel" data-message-admin-panel="reports" role="tabpanel" aria-labelledby="message-admin-reports-tab" tabindex="0" hidden>
      <p class="message-admin-panel-help">Only the reported message and reason are shown. Other conversation messages stay private.</p>
      <div class="message-reports-list" data-reports-list aria-live="polite"></div>
    </section>
  </div>
  <footer class="dialog-foot"><span></span><button class="button ghost" type="button" data-message-admin-close>Close</button></footer>
</dialog><?php endif; ?>

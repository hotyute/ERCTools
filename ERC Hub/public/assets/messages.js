(() => {
  'use strict';

  const hub = window.ERCHub;
  const root = document.querySelector('[data-messages-root]');
  if (!hub || !root) return;

  const template = root.querySelector('[data-message-state]');
  const canStartMessages = root.dataset.messageCanStart === '1';
  const canSendMessages = root.dataset.messageCanSend === '1';
  const accountCanEditMessages = root.dataset.messageCanEdit === '1';
  const accountCanDeleteMessages = root.dataset.messageCanDelete === '1';
  const isMessageAdmin = root.dataset.messageAdmin === '1';
  const messageParameters = new URLSearchParams(window.location.search);
  const notificationTarget = Number(messageParameters.get('message'));
  let notificationMessageId = Number.isSafeInteger(notificationTarget) && notificationTarget > 0 ? notificationTarget : 0;
  const searchMessageMatch = /^messages:([1-9]\d*)$/.exec(messageParameters.get('_find') || '');
  let historyMessageId = !notificationMessageId && searchMessageMatch ? Number(searchMessageMatch[1]) : 0;
  const linkedConversationId = Number(messageParameters.get('conversation') || 0);
  let messageFocusRevealed = false;
  const autoOpenReports = isMessageAdmin && messageParameters.get('reports') === '1';
  const autoOpenGroups = isMessageAdmin && messageParameters.get('groups') === '1';
  const autoOpenGroupRequests = messageParameters.get('group-requests') === '1';
  let state = { conversations: [], users: [], unread_count: 0, current_user_id: 0, initial_conversation_id: 0, image_settings: {}, link_previews_enabled: true, open_report_count: 0 };
  try {
    state = { ...state, ...JSON.parse(template?.content?.textContent || '{}') };
  } catch {
    // The server-rendered list remains usable if its enhancement state is unreadable.
  }
  let canEditMessages = accountCanEditMessages && state.action_settings?.allow_edit !== false;
  let canDeleteMessages = accountCanDeleteMessages && state.action_settings?.allow_delete !== false;
  let groupsOnApproval = state.group_creation?.requests_enabled === true;

  const list = root.querySelector('[data-conversation-list]');
  const search = root.querySelector('[data-conversation-search]');
  const inboxUnread = root.querySelector('[data-inbox-unread]');
  const filterEmpty = root.querySelector('[data-conversation-filter-empty]');
  const listEmpty = root.querySelector('[data-conversation-empty]');
  const thread = root.querySelector('[data-message-thread]');
  const searchContext = document.createElement('div');
  searchContext.className = 'message-search-context'; searchContext.hidden = true;
  const searchContextLabel = document.createElement('span'); searchContextLabel.textContent = 'Viewing a search result';
  const searchLatest = document.createElement('button'); searchLatest.type = 'button'; searchLatest.className = 'button small ghost';
  searchLatest.textContent = 'Latest messages'; searchContext.append(searchContextLabel, searchLatest); thread.prepend(searchContext);
  searchLatest.addEventListener('click', () => {
    if (threadLoading) return;
    clearMessageFocus();
    openConversation(activeConversationId, { forceBottom: true });
  });
  const threadHead = root.querySelector('[data-thread-head]');
  const threadMessages = root.querySelector('[data-thread-messages]');
  const threadAvatar = root.querySelector('[data-thread-avatar]');
  const threadName = root.querySelector('[data-thread-name]');
  const threadPosition = root.querySelector('[data-thread-position]');
  const threadPresence = root.querySelector('[data-thread-presence]');
  const threadOnline = root.querySelector('[data-thread-online]');
  const composer = root.querySelector('[data-message-composer]');
  const messageInput = root.querySelector('[data-message-input]');
  const sendButton = root.querySelector('[data-message-send]');
  const replyDraft = root.querySelector('[data-message-reply-draft]');
  const replyDraftName = root.querySelector('[data-message-reply-name]');
  const replyDraftBody = root.querySelector('[data-message-reply-body]');
  const replyCancel = root.querySelector('[data-message-reply-cancel]');
  const editDraft = root.querySelector('[data-message-edit-draft]');
  const editDraftBody = root.querySelector('[data-message-edit-body]');
  const editCancel = root.querySelector('[data-message-edit-cancel]');
  const messageImageInput = root.querySelector('[data-message-image]');
  const messageImageDraft = root.querySelector('[data-message-image-draft]');
  const inactiveNotice = root.querySelector('[data-recipient-inactive]');
  const blockButton = root.querySelector('[data-thread-block]');
  const blockLabel = root.querySelector('[data-thread-block-label]');
  const reportDialog = document.querySelector('[data-report-dialog]');
  const reportForm = reportDialog?.querySelector('[data-report-form]');
  const reportExcerpt = reportDialog?.querySelector('[data-report-excerpt]');
  const reportReason = reportDialog?.querySelector('[data-report-reason]');
  const reportSubmit = reportDialog?.querySelector('[data-report-submit]');
  const messageAdminDialog = document.querySelector('[data-message-admin-dialog]');
  const messageAdminButton = root.querySelector('[data-open-message-admin]');
  const messageAdminTabs = [...(messageAdminDialog?.querySelectorAll('[data-message-admin-tab]') || [])];
  const messageAdminPanels = [...(messageAdminDialog?.querySelectorAll('[data-message-admin-panel]') || [])];
  let activeMessageAdminTab = 'group-requests';
  let adminReportsLoad = 0;
  let adminReportReviews = 0;
  const reportsList = messageAdminDialog?.querySelector('[data-reports-list]');
  const openReportCount = messageAdminDialog?.querySelector('[data-open-report-count]');
  const adminGroupsList = messageAdminDialog?.querySelector('[data-admin-group-list]');
  const adminGroupsSearch = messageAdminDialog?.querySelector('[data-admin-group-search]');
  const adminGroupsStatus = messageAdminDialog?.querySelector('[data-admin-group-status]');
  let adminGroupsState = { groups: [], accounts: [] };
  let adminGroupsLoading = null;
  let adminGroupsLoaded = false;
  const groupRequestsButton = root.querySelector('[data-open-group-requests]');
  const groupRequestsDialog = document.querySelector('[data-group-requests-dialog]');
  const groupRequestsList = document.querySelector('[data-group-request-list]');
  const groupRequestCounts = [...document.querySelectorAll('[data-group-request-count]')];
  const groupRequestsUpdater = hub.createDOMUpdater({
    onAdd: node => {
      if (node.matches?.('.message-group-request-card, .message-admin-group-card') && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        node.animate([{ opacity: 0, transform: 'translateY(5px)' }, { opacity: 1, transform: 'none' }], { duration: 200, easing: 'ease-out' });
      }
    },
  });
  let groupRequestBusy = false;
  const composeDialog = document.querySelector('[data-compose-dialog]');
  const composeForm = composeDialog?.querySelector('[data-compose-form]');
  const recipientSearch = composeDialog?.querySelector('[data-recipient-search]');
  const recipientOptions = [...(composeDialog?.querySelectorAll('[data-recipient-option]') || [])];
  const recipientEmpty = composeDialog?.querySelector('[data-recipient-empty]');
  const recipientFilterEmpty = composeDialog?.querySelector('[data-recipient-filter-empty]');
  const composeMessage = composeDialog?.querySelector('[data-compose-message]');
  const composeCount = composeDialog?.querySelector('[data-compose-count]');
  const composeSelection = composeDialog?.querySelector('[data-compose-selection]');
  const recipientTotal = composeDialog?.querySelector('[data-recipient-total]');
  const recipientClear = composeDialog?.querySelector('[data-recipient-clear]');
  const composeSubmit = composeDialog?.querySelector('[data-compose-submit]');
  const composeImageInput = composeDialog?.querySelector('[data-compose-image]');
  const composeImageDraft = composeDialog?.querySelector('[data-compose-image-draft]');
  const composeMode = composeDialog?.querySelector('[data-compose-mode]');
  const composeGroupName = composeDialog?.querySelector('[data-compose-group-name]');
  const groupDialog = document.querySelector('[data-group-dialog]');
  const groupMembers = groupDialog?.querySelector('[data-group-members]');
  const groupName = groupDialog?.querySelector('[data-group-name]');
  const groupSearch = groupDialog?.querySelector('[data-group-search]');
  let forwardingMessage = null;
  let forwardingSourceId = 0;
  let forwardingSelection = null;
  const messageSelectionToggle = root.querySelector('[data-message-selection-toggle]');
  const messageSelectionPanel = root.querySelector('[data-message-selection-panel]');
  const messageSelectionSize = messageSelectionPanel ? hub.createSizeTransition?.(root.querySelector('[data-message-thread-tools]'), { duration: 210 }) : null;
  const messageSelection = new Map();
  let messageSelectionActive = false;
  let messageSelectionBusy = false;
  let managingGroupId = 0;
  let managingGroupAsAdmin = false;
  let managedGroupRecord = null;
  let groupSaving = false;
  const groupOwner = groupDialog?.querySelector('[data-group-owner]');
  const groupDeleteSection = groupDialog?.querySelector('[data-group-delete-section]');
  const groupDeleteName = groupDialog?.querySelector('[data-group-delete-name]');
  const groupDeleteButton = groupDialog?.querySelector('[data-group-delete]');
  const groupDeleteDisclosure = groupDeleteSection ? hub.createDisclosure?.(groupDeleteSection, { body: groupDeleteSection.querySelector('[data-group-delete-body]') }) : null;

  const currentUserId = Number(state.current_user_id || root.dataset.userId || 0);
  const lastConversationKey = Number.isSafeInteger(currentUserId) && currentUserId > 0
    ? `erc-hub-messages:last-conversation:${currentUserId}` : null;
  function savedConversationId() {
    if (!lastConversationKey) return 0;
    try {
      const id = Number(window.localStorage.getItem(lastConversationKey));
      return Number.isSafeInteger(id) && id > 0 ? id : 0;
    } catch {
      return 0;
    }
  }
  function rememberConversation(id) {
    if (!lastConversationKey || !Number.isSafeInteger(id) || id <= 0) return;
    try { window.localStorage.setItem(lastConversationKey, String(id)); } catch {
      // Private browsing or blocked storage must not prevent opening a chat.
    }
  }
  function forgetConversation(id) {
    if (!lastConversationKey || savedConversationId() !== id) return;
    try { window.localStorage.removeItem(lastConversationKey); } catch {
      // Storage is optional; the authorised inbox still determines access.
    }
  }
  let activeConversationId = Number(state.initial_conversation_id || root.dataset.initialConversation || 0);
  const savedId = savedConversationId();
  if (savedId) {
    if (!(state.conversations || []).some((conversation) => Number(conversation.id) === savedId)) forgetConversation(savedId);
    else if (!messageParameters.has('conversation')) activeConversationId = savedId;
  }
  let activeDetail = null;
  let renderedThreadKey = '';
  let renderedThreadAvatarKey = '';
  let renderedConversationId = 0;
  const renderedMessageKeys = new Map();
  const threadUpdater = hub.createDOMUpdater({
    preserve: (current, fresh) => fresh && current.dataset?.messageMedia
      && current.dataset.messageMedia === fresh.dataset.messageMedia,
    onAdd: (node) => {
      if (node.matches?.('.message-system-notice') && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        node.animate([{ opacity: 0, transform: 'translateY(3px)' }, { opacity: 1, transform: 'translateY(0)' }], { duration: 180, easing: 'ease-out' });
      }
    },
  });
  let inboxLoading = false;
  let threadLoading = false;
  let sending = false;
  let composeSending = false;
  let liveRefreshQueued = false;
  let liveRefreshRunning = false;
  let replyingTo = null;
  let jumpHighlightTimer = 0;
  let typingActive = false;
  let typingConversationId = 0;
  let typingIdleTimer = 0;
  let typingHeartbeatTimer = 0;
  let remoteTypingExpiryTimer = 0;
  let viewingConversationId = 0;
  let viewingHeartbeatTimer = 0;
  const onlineDeadlines = new Map();
  let presenceLoading = false;
  let presenceReceived = false;
  let editingMessage = null;
  let draftBeforeEdit = null;
  let reportingMessageId = 0;
  const imageDrafts = {
    thread: {
      files: [],
      input: messageImageInput,
      holder: messageImageDraft,
    },
    compose: {
      files: [],
      input: composeImageInput,
      holder: composeImageDraft,
    },
  };
  let imageUploadsEnabled = state.image_settings?.enabled !== false;
  let maximumImageBytes = Math.max(1, Math.min(30 * 1024 * 1024, Number(state.image_settings?.max_bytes || (5 * 1024 * 1024))));
  let maximumFiles = Math.max(1, Math.min(10, Number(state.image_settings?.max_files || 10)));
  let maximumTotalBytes = Math.max(1, Math.min(30 * 1024 * 1024, Number(state.image_settings?.max_total_bytes || (30 * 1024 * 1024))));
  let imageLifetimeSeconds = Math.max(60, Number(state.image_settings?.lifetime_seconds || (2 * 24 * 60 * 60)));
  const supportedImageTypes = new Set(['image/jpeg', 'image/png', 'image/gif', 'image/webp']);
  const supportedFileExtensions = new Set(['jpg', 'jpeg', 'png', 'gif', 'webp', 'mp3', 'm4a', 'ogg', 'wav', 'mp4', 'webm', 'ogv', 'pdf', 'txt', 'csv', 'rtf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp']);

  function initials(person) {
    const custom = String(person?.other_initials ?? person?.initials ?? '').trim();
    if (custom) return custom.slice(0, 6).toUpperCase();
    const name = String(person?.other_name ?? person?.display_name ?? person?.username ?? '—').trim();
    const parts = name.split(/\s+/).filter(Boolean);
    return (parts.length > 1 ? `${parts[0][0]}${parts.at(-1)[0]}` : name.slice(0, 2)).toUpperCase();
  }

  function element(tag, className = '', text = '') {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== '') node.textContent = text;
    return node;
  }

  function syncGroupCreationPolicy() {
    const allowed = canStartMessages && canSendMessages && (isMessageAdmin || groupsOnApproval);
    const button = root.querySelector('[data-new-group]');
    if (button) {
      button.hidden = !allowed;
      const label = [...button.childNodes].find(node => node.nodeType === Node.TEXT_NODE);
      if (label) label.textContent = isMessageAdmin ? 'New Group ' : 'Request Group ';
    }
    const option = composeMode?.querySelector('option[value="group"]');
    if (option) {
      option.disabled = !allowed;
      option.hidden = !allowed;
      option.textContent = isMessageAdmin ? 'Group Chat — Shared Replies' : 'Group Request — Approval Required';
    }
    if (composeMode?.value === 'group' && !allowed && composeDialog?.open) {
      hub.toast('Group Requests Disabled', 'Only Administrators can create groups. Your request has not been submitted.');
    }
    syncComposeMode();
  }

  function renderGroupRequests() {
    if (!groupRequestsList || groupRequestBusy) return;
    const requests = state.group_requests || [];
    if (groupRequestsButton) {
      groupRequestsButton.hidden = requests.length === 0;
    }
    groupRequestCounts.forEach(counter => setCount(counter, requests.length));
    updateMessageAdminCount();
    const wanted = requests.map(request => {
      const card = element('article', 'message-group-request-card');
      card.dataset.liveKey = `group-request:${request.id}`;
      card.dataset.groupRequestId = String(request.id);
      const copy = element('div', 'message-group-request-copy');
      copy.append(element('strong', '', request.group_name), element('small', '', `Requested by ${request.requester_name} · ${readableTime(request.created_at)}`));
      copy.append(element('p', '', `Members: ${request.requester_name}, ${(request.recipient_names || []).join(', ')}`));
      card.append(copy);
      if (isMessageAdmin) {
        const actions = element('div', 'message-group-request-actions');
        for (const [decision, label, className] of [['reject', 'Decline', 'button small ghost danger'], ['approve', 'Approve', 'button small primary']]) {
          const action = element('button', className, label);
          action.type = 'button'; action.dataset.groupRequestDecision = decision;
          action.setAttribute('aria-label', `${label} ${request.group_name}`);
          actions.append(action);
        }
        card.append(actions);
      } else card.append(element('span', 'message-group-request-pending', 'Awaiting Approval'));
      return card;
    });
    if (!wanted.length) {
      const empty = element('div', 'message-list-empty compact');
      empty.dataset.liveKey = 'group-requests-empty';
      empty.append(element('strong', '', 'No Pending Requests'), element('small', '', isMessageAdmin ? 'New group requests will appear here for your review.' : 'You have no groups awaiting Administrator approval.'));
      wanted.push(empty);
    }
    groupRequestsUpdater.children(groupRequestsList, wanted);
  }

  groupRequestsButton?.addEventListener('click', () => { renderGroupRequests(); hub.showDialog(groupRequestsDialog); });
  groupRequestsDialog?.querySelectorAll('[data-group-requests-close]').forEach(button => button.addEventListener('click', () => hub.closeDialog(groupRequestsDialog)));
  groupRequestsList?.addEventListener('click', async event => {
    const button = event.target.closest('[data-group-request-decision]');
    if (!button || !isMessageAdmin || groupRequestBusy) return;
    const id = Number(button.closest('[data-group-request-id]')?.dataset.groupRequestId);
    const request = (state.group_requests || []).find(item => Number(item.id) === id);
    const decision = button.dataset.groupRequestDecision;
    if (!request || !['approve', 'reject'].includes(decision)) return;
    const approved = decision === 'approve';
    if (!await hub.confirm({ title: approved ? 'Approve Group?' : 'Decline Group Request?',
      message: approved ? `Create “${request.group_name}” with the listed members? They will be notified and can start messaging.` : `Decline “${request.group_name}”? The requester will be notified; no group will be created.`,
      confirmLabel: approved ? 'Approve Group' : 'Decline Request', danger: !approved })) return;
    groupRequestBusy = true;
    groupRequestsList.querySelectorAll('button').forEach(action => { action.disabled = true; });
    try {
      await hub.api(`/api/messages/group-requests/${id}/${decision}`, { method: 'POST', body: {} });
      hub.toast(approved ? 'Group Approved' : 'Request Declined', approved ? 'The group has been created and its members notified.' : 'The requester has been notified.');
    } catch (error) {
      hub.toast('Request Not Reviewed', error.message, 'error', 5000);
    } finally {
      await refreshInbox();
      groupRequestBusy = false;
      renderGroupRequests();
    }
  });

  const linkPreviews = window.ERCHubLinkPreviews.create({ hover: false });

  function readableTime(value) {
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return '';
    const today = new Date();
    return date.toDateString() === today.toDateString()
      ? new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit' }).format(date)
      : new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'short' }).format(date);
  }

  function readableDay(value) {
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return '';
    const today = new Date();
    const yesterday = new Date(today);
    yesterday.setDate(today.getDate() - 1);
    if (date.toDateString() === today.toDateString()) return 'Today';
    if (date.toDateString() === yesterday.toDateString()) return 'Yesterday';
    return new Intl.DateTimeFormat('en-GB', { weekday: 'short', day: 'numeric', month: 'long', year: date.getFullYear() === today.getFullYear() ? undefined : 'numeric' }).format(date);
  }

  function messageExcerpt(value, limit = 150) {
    const copy = String(value || '').replace(/\s+/g, ' ').trim();
    return copy.length > limit ? `${copy.slice(0, limit - 1).trimEnd()}…` : copy;
  }

  function attachmentDescription(message, fallback = 'Message') {
    const copy = messageExcerpt(message?.body);
    if (copy) return copy;
    if (message?.has_image) return attachmentLabel(message.image_mime_type, message.image_original_name, message.image_expired);
    return fallback;
  }

  function attachmentLabel(mimeType, name, expired = false) {
    const mime = String(mimeType || '').toLowerCase();
    const kind = supportedImageTypes.has(mime) ? 'image' : mime.startsWith('audio/') ? 'audio' : mime.startsWith('video/') ? 'video' : 'file';
    if (expired) return `Expired ${kind}`;
    return kind === 'image' ? 'Photo' : ['audio', 'video'].includes(kind) ? kind[0].toUpperCase() + kind.slice(1) : `File: ${name || 'Attachment'}`;
  }

  function readableFileSize(bytes) {
    const value = Number(bytes || 0);
    if (value < 1024 * 1024) return `${Math.max(1, Math.round(value / 1024))} KB`;
    return `${(value / (1024 * 1024)).toFixed(value >= 10 * 1024 * 1024 ? 0 : 1)} MB`;
  }

  function readableDuration(seconds) {
    if (seconds % 86400 === 0) {
      const days = seconds / 86400;
      return `${days} day${days === 1 ? '' : 's'}`;
    }
    const hours = Math.round(seconds / 3600);
    return `${hours} hour${hours === 1 ? '' : 's'}`;
  }

  function clearImageDraft(kind) {
    const draft = imageDrafts[kind];
    if (!draft) return;
    draft.files.forEach((entry) => { if (entry.objectUrl) URL.revokeObjectURL(entry.objectUrl); });
    draft.files = [];
    if (draft.input) draft.input.value = '';
    renderImageDrafts(kind);
  }

  function attachmentDraftBusy(kind) {
    return kind === 'thread' ? sending || Boolean(editingMessage) : composeSending;
  }

  function syncAttachmentDraftControls(kind) {
    const draft = imageDrafts[kind];
    const busy = attachmentDraftBusy(kind);
    if (draft.input) draft.input.disabled = busy;
    draft.holder?.querySelectorAll('button').forEach((button) => { button.disabled = busy; });
  }

  function renderImageDrafts(kind) {
    const draft = imageDrafts[kind];
    if (!draft.holder) return;
    draft.holder.replaceChildren();
    draft.holder.hidden = draft.files.length === 0;
    draft.files.forEach((entry) => {
      const row = element('div', `message-image-draft${kind === 'compose' ? ' compact' : ''}`);
      row.setAttribute('role', 'listitem');
      const preview = entry.objectUrl ? element('img') : element('span', 'message-file-draft-icon',
        entry.file.type.startsWith('audio/') ? '♫' : entry.file.type.startsWith('video/') ? '▶' : '📎');
      if (entry.objectUrl) {
        preview.src = entry.objectUrl;
        preview.alt = `Preview of ${entry.file.name}`;
      } else preview.setAttribute('aria-hidden', 'true');
      const copy = element('span');
      const name = element('strong', '', entry.file.name);
      name.setAttribute(`data-${kind === 'thread' ? 'message' : 'compose'}-image-name`, '');
      name.title = entry.file.name;
      copy.append(name, element('small', '', `${readableFileSize(entry.file.size)} · Removed after ${readableDuration(imageLifetimeSeconds)}`));
      const remove = element('button', '', '×');
      remove.type = 'button';
      remove.setAttribute(`data-${kind === 'thread' ? 'message' : 'compose'}-image-remove`, '');
      remove.setAttribute('aria-label', `Remove ${entry.file.name}`);
      remove.addEventListener('click', () => {
        if (attachmentDraftBusy(kind)) return;
        if (entry.objectUrl) URL.revokeObjectURL(entry.objectUrl);
        draft.files = draft.files.filter((item) => item !== entry);
        renderImageDrafts(kind);
      });
      row.append(preview, copy, remove);
      draft.holder.append(row);
      if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        row.animate([{ opacity: 0, transform: 'translateY(4px)' }, { opacity: 1, transform: 'none' }], { duration: 160, easing: 'ease-out' });
      }
    });
    if (kind === 'thread') updateComposerState();
    else updateComposeState();
  }

  function selectImages(kind, selectedFiles) {
    const draft = imageDrafts[kind];
    if (!draft || attachmentDraftBusy(kind)) return;
    const key = (file) => `${file.name}\0${file.size}\0${file.lastModified}\0${file.type}`;
    const known = new Set(draft.files.map((entry) => key(entry.file)));
    const files = [...selectedFiles].filter((file) => {
      if (known.has(key(file))) return false;
      known.add(key(file));
      return true;
    });
    if (draft.input) draft.input.value = '';
    if (!files.length) return;
    if (!imageUploadsEnabled) {
      hub.toast('Attachments disabled', 'An Administrator has disabled private-message attachments.', 'error', 5000);
      return;
    }
    if (draft.files.length + files.length > maximumFiles) {
      hub.toast('Too many attachments', `Select up to ${maximumFiles} files at once.`, 'error', 5000);
      return;
    }
    for (const file of files) {
      const extension = String(file.name || '').split('.').pop().toLowerCase();
      if (!supportedFileExtensions.has(extension) && !supportedImageTypes.has(String(file.type || '').toLowerCase())) {
        hub.toast('Files not selected', 'Choose photos, audio, video, PDFs, text files, or Office documents.', 'error', 5000);
        return;
      }
      if (file.size > maximumImageBytes || file.size <= 0) {
        hub.toast('Files not selected', file.size <= 0 ? `${file.name} is empty.` : `${file.name} exceeds the ${readableFileSize(maximumImageBytes)} per-file limit.`, 'error', 5000);
        return;
      }
    }
    if ([...draft.files.map((entry) => entry.file), ...files].reduce((total, file) => total + file.size, 0) > maximumTotalBytes) {
      hub.toast('Attachments are too large', `Select files totalling no more than ${readableFileSize(maximumTotalBytes)}.`, 'error', 5000);
      return;
    }
    draft.files.push(...files.map((file) => ({ file, objectUrl: supportedImageTypes.has(file.type.toLowerCase()) ? URL.createObjectURL(file) : '' })));
    renderImageDrafts(kind);
  }

  function appendDraftAttachments(body, files) {
    files.forEach((file) => body.append(files.length === 1 ? 'attachment' : 'attachments[]', file, file.name || 'message-attachment'));
  }

  function pastedAttachment(event, kind) {
    const clipboard = event.clipboardData;
    if (!clipboard || attachmentDraftBusy(kind)) return;
    const files = [...(clipboard.files || [])];
    if (!files.length) {
      for (const item of clipboard.items || []) {
        if (item.kind !== 'file') continue;
        const file = item.getAsFile();
        if (file) files.push(file);
      }
    }
    if (!files.length) return; // Leave ordinary text paste untouched.
    event.preventDefault();
    const pastedFiles = files.map((file, index) => {
      const type = String(file.type || '').toLowerCase();
      const extension = {
        'image/jpeg': 'jpg', 'image/png': 'png', 'image/gif': 'gif', 'image/webp': 'webp',
        'audio/mpeg': 'mp3', 'audio/mp4': 'm4a', 'audio/x-m4a': 'm4a', 'audio/ogg': 'ogg',
        'audio/wav': 'wav', 'audio/x-wav': 'wav', 'video/mp4': 'mp4', 'video/webm': 'webm', 'video/ogg': 'ogv',
      }[type];
      const mediaKind = type.startsWith('image/') ? 'image' : type.startsWith('audio/') ? 'audio' : 'video';
      return extension && !supportedFileExtensions.has(String(file.name || '').split('.').pop().toLowerCase())
        ? new File([file], `Pasted ${mediaKind}${index ? ` ${index + 1}` : ''}.${extension}`, { type, lastModified: file.lastModified || Date.now() })
        : file;
    });
    selectImages(kind, pastedFiles);
  }

  function readableImageExpiry(value) {
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return `Removed after ${readableDuration(imageLifetimeSeconds)}`;
    return `Expires ${new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }).format(date)}`;
  }

  function messageAuthor(message) {
    return Number(message?.sender_user_id) === Number(state.current_user_id)
      ? 'you'
      : (message?.sender_name || 'this person');
  }

  function renderReplyDraft() {
    const active = Boolean(replyingTo);
    if (composer) composer.classList.toggle('replying', active);
    if (replyDraft) replyDraft.hidden = !active;
    if (!active) return;
    if (replyDraftName) replyDraftName.textContent = messageAuthor(replyingTo);
    if (replyDraftBody) replyDraftBody.textContent = attachmentDescription(replyingTo);
  }

  function clearReply({ focus = false } = {}) {
    replyingTo = null;
    renderReplyDraft();
    if (focus) messageInput?.focus();
  }

  function renderEditDraft() {
    const active = Boolean(editingMessage);
    if (composer) composer.classList.toggle('editing', active);
    if (editDraft) editDraft.hidden = !active;
    if (editDraftBody) editDraftBody.textContent = active ? attachmentDescription(editingMessage) : '';
    if (sendButton) {
      const label = [...sendButton.childNodes].find((node) => node.nodeType === Node.TEXT_NODE);
      if (label) label.textContent = active ? 'Save ' : 'Send ';
      const icon = sendButton.querySelector('span');
      if (icon) icon.textContent = active ? '✓' : '→';
      sendButton.setAttribute('aria-label', active ? 'Save edited message' : 'Send message');
    }
    updateComposerState();
  }

  function syncComposerVisibility() {
    const conversation = activeDetail?.conversation;
    if (composer) composer.hidden = !((canSendMessages && conversation?.other_active && !conversation.blocked_by_me && !conversation.blocked_for_me) || (canEditMessages && editingMessage));
  }

  function finishEditing({ restoreDraft = true, focus = false } = {}) {
    const saved = draftBeforeEdit;
    editingMessage = null;
    draftBeforeEdit = null;
    if (messageInput) messageInput.value = restoreDraft ? String(saved?.message || '') : '';
    replyingTo = restoreDraft ? (saved?.replyingTo || null) : null;
    renderReplyDraft();
    renderEditDraft();
    syncComposerVisibility();
    resizeComposer();
    updateComposerState();
    if (focus) messageInput?.focus();
  }

  function beginEdit(messageId) {
    if (!canEditMessages || !messageInput) return;
    const message = (activeDetail?.messages || []).find((item) => Number(item.id) === Number(messageId));
    if (!message || !message.is_mine || message.is_deleted) {
      hub.toast('Cannot edit message', 'Only your own available messages can be edited.', 'error', 4000);
      return;
    }
    if (editingMessage) finishEditing({ restoreDraft: true });
    stopLocalTyping();
    draftBeforeEdit = {
      message: messageInput?.value || '',
      replyingTo,
    };
    editingMessage = message;
    replyingTo = null;
    if (messageInput) messageInput.value = message.body;
    renderReplyDraft();
    renderEditDraft();
    syncComposerVisibility();
    resizeComposer();
    messageInput?.focus();
    messageInput?.setSelectionRange(messageInput.value.length, messageInput.value.length);
  }

  function beginReply(messageId) {
    if (!canSendMessages || !messageInput || activeDetail?.conversation?.blocked_by_me || activeDetail?.conversation?.blocked_for_me) return;
    const message = (activeDetail?.messages || []).find((item) => Number(item.id) === Number(messageId));
    if (!message || message.is_deleted) {
      hub.toast('Cannot reply', 'That message is no longer available.', 'error', 4000);
      return;
    }
    if (editingMessage) finishEditing({ restoreDraft: true });
    replyingTo = message;
    renderReplyDraft();
    messageInput?.focus();
  }

  function jumpToMessage(messageId) {
    const target = threadMessages?.querySelector(`[data-message-id="${Number(messageId)}"]`);
    if (!target) {
      hub.toast('Original message is not in view', 'It may be older than the messages currently loaded or hidden by a cleared chat.', 'error', 4500);
      return;
    }
    threadMessages.querySelectorAll('.message-jump-highlight').forEach((item) => item.classList.remove('message-jump-highlight'));
    target.scrollIntoView({ behavior: 'smooth', block: 'center' });
    target.classList.add('message-jump-highlight');
    window.clearTimeout(jumpHighlightTimer);
    jumpHighlightTimer = window.setTimeout(() => target.classList.remove('message-jump-highlight'), 1500);
  }

  function cacheOnlineStatus(userId, online, seconds) {
    const id = Number(userId);
    if (!Number.isSafeInteger(id) || id <= 0) return;
    onlineDeadlines.set(id, online ? Date.now() + Math.max(0, Math.min(45, Number(seconds) || 0)) * 1000 : 0);
  }

  function cacheInboxPresence() {
    if (presenceReceived) return; // Older content responses must not overwrite live status.
    (state.conversations || []).forEach(person => cacheOnlineStatus(person.other_user_id, person.other_online, person.other_online_for));
    (state.users || []).forEach(person => cacheOnlineStatus(person.id, person.online, person.online_for));
  }

  function isOnline(userId) {
    return (onlineDeadlines.get(Number(userId)) || 0) > Date.now();
  }

  function updateOnlineDot(dot, online) {
    if (!dot) return;
    const next = online ? '1' : '0';
    if (dot.dataset.online === next) return;
    const changed = dot.dataset.online !== undefined;
    dot.dataset.online = next;
    dot.classList.toggle('online', online);
    if (dot.getAttribute('aria-hidden') !== 'true') dot.setAttribute('aria-label', online ? 'Online' : 'Offline');
    dot.title = online ? 'Online' : 'Offline';
    if (changed && dot.isConnected && !document.hidden && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
      dot.getAnimations().forEach(animation => animation.cancel());
      dot.animate([{ transform: 'scale(1)', opacity: .5 }, { transform: 'scale(1.35)', opacity: 1 }, { transform: 'scale(1)', opacity: 1 }], { duration: 280, easing: 'ease-out' });
    }
  }

  function syncOnlineIndicators() {
    const conversations = new Map((state.conversations || []).map(person => [Number(person.id), person]));
    list?.querySelectorAll('[data-conversation-row]').forEach(row => {
      const person = conversations.get(Number(row.dataset.conversationId));
      const online = Boolean(person && person.other_active !== false && !person.blocked_by_me && !person.blocked_for_me && isOnline(person.other_user_id));
      updateOnlineDot(row.querySelector('[data-message-online-dot]'), online);
    });
    composeDialog?.querySelectorAll('[data-recipient-presence]').forEach(status => {
      const online = isOnline(status.dataset.recipientPresence);
      updateOnlineDot(status.querySelector('[data-message-online-dot]'), online);
      status.classList.toggle('online', online);
      const label = status.querySelector('[data-online-label]');
      const text = online ? 'Online' : 'Offline';
      if (label && label.textContent !== text) label.textContent = text;
    });
    if (activeDetail?.conversation) renderThreadPresence(activeDetail.conversation);
  }

  async function refreshOnlineStatus() {
    if (presenceLoading || document.hidden) return;
    presenceLoading = true;
    const started = Date.now();
    try {
      const response = await hub.api('/api/messages/presence');
      if (!Array.isArray(response.data)) return;
      presenceReceived = true;
      onlineDeadlines.clear();
      response.data.forEach(status => cacheOnlineStatus(status.user_id, status.online, Number(status.expires_in) - (Date.now() - started) / 1000));
      syncOnlineIndicators();
    } catch {
      // Status expires locally too. Network problems must not interrupt messages.
    } finally { presenceLoading = false; }
  }

  function renderThreadPresence(conversation) {
    const isTyping = Boolean(conversation?.other_active && !conversation?.blocked_by_me && !conversation?.blocked_for_me && conversation?.other_typing);
    const available = Boolean(conversation?.other_active && !conversation?.blocked_by_me && !conversation?.blocked_for_me);
    const online = available && isOnline(conversation?.other_user_id);
    updateOnlineDot(threadOnline, online);
    if (threadOnline) threadOnline.hidden = Boolean(conversation?.is_group);
    if (thread) thread.classList.toggle('other-typing', isTyping);
    if (!threadPresence) return;
    threadPresence.classList.toggle('typing', isTyping);
    threadPresence.classList.toggle('online', online);
    const typingNames = (conversation?.members || []).filter(member => member.is_typing && Number(member.id) !== currentUserId).map(member => member.display_name);
    const text = isTyping
      ? (conversation?.is_group && typingNames.length ? `${typingNames.slice(0, 2).join(', ')}${typingNames.length > 2 ? ' and others' : ''} typing…` : 'Typing…')
      : (conversation?.is_closed ? 'Group closed · history only' : (available ? (conversation?.is_group ? 'Group conversation' : (online ? 'Online' : 'Offline')) : 'Messaging unavailable'));
    if (threadPresence.textContent !== text) {
      threadPresence.textContent = text;
      if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        threadPresence.animate([{ opacity: .35 }, { opacity: 1 }], { duration: 180, easing: 'ease-out' });
      }
    }
  }

  function armRemoteTypingExpiry() {
    window.clearTimeout(remoteTypingExpiryTimer);
    const hasTyping = Boolean(activeDetail?.conversation?.other_typing)
      || (state.conversations || []).some((conversation) => conversation.other_typing);
    if (!hasTyping) return;
    remoteTypingExpiryTimer = window.setTimeout(() => {
      (state.conversations || []).forEach((conversation) => { conversation.other_typing = false; });
      if (activeDetail?.conversation) activeDetail.conversation.other_typing = false;
      syncTypingIndicators();
    }, 7200);
  }

  function publishTyping(isTyping, conversationId) {
    if (!canSendMessages || !conversationId) return;
    hub.api(`/api/messages/${conversationId}/typing`, {
      method: 'POST',
      body: { is_typing: Boolean(isTyping) },
    }).catch(() => {
      // Typing presence is deliberately best-effort and never interrupts chat.
    });
  }

  function publishViewing(isViewing, conversationId) {
    if (!conversationId) return;
    hub.api(`/api/messages/${conversationId}/presence`, {
      method: 'POST',
      body: { is_viewing: Boolean(isViewing) },
    }).catch(() => {
      // Presence expires server-side, so a lost final update is harmless.
    });
  }

  function stopViewing({ notify = true } = {}) {
    const conversationId = viewingConversationId;
    viewingConversationId = 0;
    window.clearInterval(viewingHeartbeatTimer);
    viewingHeartbeatTimer = 0;
    if (notify && conversationId) publishViewing(false, conversationId);
  }

  function startViewing(conversationId) {
    if (historyMessageId && conversationId === linkedConversationId) return;
    if (!conversationId || document.visibilityState === 'hidden') return;
    if (viewingConversationId === conversationId) return;
    stopViewing();
    viewingConversationId = conversationId;
    publishViewing(true, conversationId);
    viewingHeartbeatTimer = window.setInterval(() => {
      if (viewingConversationId && document.visibilityState === 'visible') {
        publishViewing(true, viewingConversationId);
      }
    }, 15000);
  }

  function stopLocalTyping({ notify = true } = {}) {
    const conversationId = typingConversationId;
    const wasActive = typingActive;
    typingActive = false;
    typingConversationId = 0;
    window.clearTimeout(typingIdleTimer);
    window.clearInterval(typingHeartbeatTimer);
    typingIdleTimer = 0;
    typingHeartbeatTimer = 0;
    if (notify && wasActive && conversationId) publishTyping(false, conversationId);
  }

  function updateLocalTyping() {
    const canType = Boolean(
      canSendMessages
      && activeConversationId
      && activeDetail?.conversation?.other_active
      && !activeDetail?.conversation?.blocked_by_me
      && !activeDetail?.conversation?.blocked_for_me
      && messageInput?.value.trim()
      && !sending
      && !editingMessage
    );
    if (!canType) {
      stopLocalTyping();
      return;
    }

    window.clearTimeout(typingIdleTimer);
    if (!typingActive || typingConversationId !== activeConversationId) {
      stopLocalTyping();
      typingActive = true;
      typingConversationId = activeConversationId;
      publishTyping(true, typingConversationId);
      typingHeartbeatTimer = window.setInterval(() => {
        if (typingActive && document.visibilityState === 'visible') {
          publishTyping(true, typingConversationId);
        }
      }, 2800);
    }
    typingIdleTimer = window.setTimeout(() => stopLocalTyping(), 1800);
  }

  function setCount(node, value) {
    if (!node) return;
    const count = Math.max(0, Number(value || 0));
    node.textContent = String(Math.min(99, count));
    node.hidden = count === 0;
  }

  function updateUnreadCounts(value) {
    const count = Math.max(0, Number(value || 0));
    state.unread_count = count;
    setCount(inboxUnread, count);
    setCount(document.querySelector('[data-message-badge]'), count);
    document.querySelectorAll('[data-site-nav-id="messages"] > b').forEach((badge) => setCount(badge, count));
  }

  function updateReportCount(value) {
    if (!isMessageAdmin) return;
    state.open_report_count = Math.max(0, Number(value || 0));
    setCount(openReportCount, state.open_report_count);
    updateMessageAdminCount();
  }

  function updateMessageAdminCount() {
    if (!messageAdminButton) return;
    const count = (state.group_requests || []).length + Math.max(0, Number(state.open_report_count || 0));
    setCount(messageAdminButton.querySelector('[data-message-admin-count]'), count);
  }

  function filteredConversations() {
    const query = (search?.value || '').trim().toLowerCase();
    return (state.conversations || []).filter((conversation) => {
      const haystack = [conversation.other_name, conversation.other_username, conversation.other_position, conversation.last_message,
        ...(conversation.members || []).map(member => member.display_name)].join(' ').toLowerCase();
      return !query || haystack.includes(query);
    });
  }

  // Presence changes frequently; they must not replace message cards or reload
  // their attachment and link-preview images.
  function inboxContentKey(conversations) {
    return JSON.stringify((conversations || []).map(({ other_typing, other_online, other_online_for, members, ...content }) =>
      ({ ...content, members: (members || []).map(({ is_typing, ...member }) => member) })));
  }

  function renderConversationPreview(preview, conversation) {
    preview.replaceChildren();
    preview.classList.toggle('typing', Boolean(conversation.other_typing));
    if (conversation.other_typing) {
      preview.textContent = 'Typing…';
      return;
    }
    if (!conversation.last_system_event && Number(conversation.last_sender_user_id) === Number(state.current_user_id)) preview.append(element('em', '', 'You:'));
    const previewText = conversation.history_cleared
      ? 'Chat cleared'
      : (conversation.last_message_deleted ? 'Message deleted' : (conversation.last_message || 'Conversation started'));
    preview.append(document.createTextNode(`${preview.childNodes.length ? ' ' : ''}${previewText}`));
  }

  function syncTypingIndicators() {
    if (list) {
      list.querySelectorAll('[data-conversation-row]').forEach((row) => {
        const conversation = (state.conversations || []).find((item) => Number(item.id) === Number(row.dataset.conversationId));
        const preview = row.querySelector('small');
        if (conversation && preview && preview.classList.contains('typing') !== Boolean(conversation.other_typing)) {
          renderConversationPreview(preview, conversation);
        }
      });
    }
    const current = (state.conversations || []).find((item) => Number(item.id) === activeConversationId);
    if (activeDetail?.conversation && current) {
      activeDetail.conversation.other_typing = current.other_typing;
      activeDetail.conversation.members = current.members;
      activeDetail.conversation.other_active = current.other_active;
      activeDetail.conversation.is_closed = current.is_closed;
      renderThreadPresence(activeDetail.conversation);
    }
    armRemoteTypingExpiry();
    syncOnlineIndicators();
  }

  function renderInbox() {
    if (!list) return;
    const conversations = filteredConversations();
    list.querySelectorAll('[data-conversation-row]').forEach((row) => row.remove());
    conversations.forEach((conversation, index) => {
      const row = element('button', 'conversation-row');
      row.type = 'button';
      row.dataset.conversationRow = '';
      row.dataset.conversationId = String(conversation.id);
      row.classList.toggle('active', Number(conversation.id) === activeConversationId);
      row.classList.toggle('unread', Number(conversation.unread_count || 0) > 0);
      row.setAttribute('aria-label', `Open conversation with ${conversation.other_name}`);

      const avatar = hub.applyAvatar(element('span', 'person-avatar', initials(conversation)), conversation);
      if (conversation.is_group) groupAvatar(avatar);
      const avatarPresence = element('span', 'message-avatar-presence');
      const onlineDot = element('span', 'message-online-dot');
      onlineDot.dataset.messageOnlineDot = '';
      onlineDot.setAttribute('role', 'img');
      updateOnlineDot(onlineDot, isOnline(conversation.other_user_id));
      onlineDot.hidden = Boolean(conversation.is_group);
      avatarPresence.append(avatar, onlineDot);
      const copy = element('span', 'conversation-row-copy');
      const heading = element('span');
      const name = element('strong', '', conversation.other_name || conversation.other_username || 'ERC user');
      const time = element('time', '', readableTime(conversation.last_message_at || conversation.updated_at));
      time.dateTime = conversation.last_message_at || conversation.updated_at || '';
      heading.append(name, time);
      const preview = element('small');
      renderConversationPreview(preview, conversation);
      copy.append(heading, preview);
      const unread = element('b', '', String(Math.min(99, Number(conversation.unread_count || 0))));
      unread.hidden = Number(conversation.unread_count || 0) === 0;
      row.append(avatarPresence, copy, unread);
      row.addEventListener('click', () => openConversation(Number(conversation.id), { forceBottom: true }));
      list.insertBefore(row, filterEmpty || list.lastChild);
    });

    if (listEmpty) listEmpty.hidden = (state.conversations || []).length !== 0;
    if (filterEmpty) filterEmpty.hidden = conversations.length !== 0 || (state.conversations || []).length === 0;
    armRemoteTypingExpiry();
    syncOnlineIndicators();
  }

  function showThreadState(icon, title, copy, withCompose = false) {
    setMessageSelection(false, false);
    if (!threadMessages) return;
    renderedThreadKey = '';
    renderedConversationId = 0;
    linkPreviews.close(true);
    threadMessages.replaceChildren();
    renderedMessageKeys.clear();
    const holder = element('div', 'message-thread-state');
    holder.append(element('span', '', icon), element('strong', '', title), element('small', '', copy));
    if (withCompose && canStartMessages) {
      const button = element('button', 'button ghost', 'Start a conversation');
      button.type = 'button';
      button.addEventListener('click', openCompose);
      holder.append(button);
    }
    threadMessages.append(holder);
    if (threadHead) threadHead.hidden = true;
    if (thread) thread.classList.remove('other-typing');
    if (composer) composer.hidden = true;
    if (inactiveNotice) inactiveNotice.hidden = true;
  }

  function readReceiptLabel(conversation, messageId) {
    const others = (conversation.members || []).filter(member => Number(member.id) !== currentUserId);
    const seen = others.filter(member => Number(member.last_read_message_id) >= messageId);
    return conversation.is_group ? `${seen.length} of ${others.length} read${seen.length ? ': ' + seen.map(member => member.display_name).join(', ') : ''}` : '';
  }

  function updateThreadDelivery(conversation) {
    const groupControl = root.querySelector('[data-thread-group]');
    if (groupControl) groupControl.hidden = !conversation.is_group;
    if (blockButton) {
      blockButton.hidden = Boolean(conversation.is_group);
      const blocked = Boolean(conversation.blocked_by_me);
      if (blockLabel) blockLabel.textContent = blocked ? 'Unblock' : 'Block';
      blockButton.setAttribute('aria-label', `${blocked ? 'Unblock' : 'Block'} ${conversation.other_name || 'this person'}`);
      blockButton.classList.toggle('is-blocked', blocked);
    }
    if (inactiveNotice) {
      const unavailable = !conversation.other_active || conversation.blocked_by_me || conversation.blocked_for_me;
      inactiveNotice.hidden = !unavailable;
      const copy = inactiveNotice.querySelector('p');
      if (copy) copy.textContent = conversation.is_closed ? 'This group has been closed by its owner. The conversation history is kept, but no new messages can be sent.' : conversation.blocked_by_me
        ? 'You blocked this person. Unblock them to send messages. Existing messages remain available.'
        : (conversation.blocked_for_me ? (conversation.is_group ? 'One or more group members are not currently receiving messages. You cannot send to this group right now.' : 'This person is not currently receiving messages') : 'New messages cannot be sent to this account right now. Existing messages remain available.');
    }
  }

  function updateThreadIdentity(conversation) {
    const avatarKey = JSON.stringify([Number(conversation.id), Boolean(conversation.is_group),
      conversation.is_group ? '' : initials(conversation),
      hub.avatarColour?.(conversation) || conversation.other_avatar_colour || '']);
    if (threadAvatar && avatarKey !== renderedThreadAvatarKey) {
      // The legacy teal class overrides the profile-colour CSS variables.
      threadAvatar.classList.remove('teal');
      threadAvatar.textContent = conversation.is_group ? '' : initials(conversation);
      hub.applyAvatar(threadAvatar, conversation);
      if (conversation.is_group) groupAvatar(threadAvatar);
      renderedThreadAvatarKey = avatarKey;
    }
    const name = conversation.other_name || conversation.other_username || 'ERC user';
    const position = conversation.other_position || 'ERC Hub user';
    if (threadName && threadName.textContent !== name) threadName.textContent = name;
    if (threadPosition && threadPosition.textContent !== position) threadPosition.textContent = position;
  }

  function renderThread(data, { forceBottom = false } = {}) {
    if (!data?.conversation || !threadMessages) return;
    if (renderedConversationId && renderedConversationId !== Number(data.conversation.id)) setMessageSelection(false, false);
    const wasNearBottom = threadMessages.scrollHeight - threadMessages.scrollTop - threadMessages.clientHeight < 110;
    const nextThreadKey = JSON.stringify([
      Number(data.conversation.cleared_through_message_id || 0),
      Boolean(data.conversation.other_active),
      Boolean(data.conversation.blocked_by_me),
      Boolean(data.conversation.blocked_for_me),
      data.conversation.group_name,
      data.conversation.member_count,
      data.messages || [],
      Boolean(state.link_previews_enabled),
      canEditMessages, canDeleteMessages,
    ]);
    const sameMessages = renderedConversationId === Number(data.conversation.id)
      && renderedThreadKey === nextThreadKey;
    activeDetail = data;
    const conversation = data.conversation;
    if (!presenceReceived && typeof conversation.other_online === 'boolean') cacheOnlineStatus(conversation.other_user_id, conversation.other_online, conversation.other_online_for);
    const messages = data.messages || [];

    if (replyingTo) {
      const refreshedReply = messages.find((message) => Number(message.id) === Number(replyingTo.id));
      replyingTo = refreshedReply && !refreshedReply.is_deleted ? refreshedReply : null;
    }
    if (editingMessage) {
      const refreshedEdit = messages.find((message) => Number(message.id) === Number(editingMessage.id));
      if (!refreshedEdit || !refreshedEdit.is_mine || refreshedEdit.is_deleted) {
        finishEditing({ restoreDraft: true });
      } else {
        editingMessage = refreshedEdit;
      }
    }
    renderReplyDraft();
    renderEditDraft();

    if (threadHead) threadHead.hidden = false;
    renderThreadPresence(conversation);
    syncComposerVisibility();
    updateThreadDelivery(conversation);
    // Profile changes must refresh even when no messages have changed.
    updateThreadIdentity(conversation);

    if (sameMessages) {
      syncMessageSelection();
      const latestMine = [...threadMessages.querySelectorAll('.message-bubble-row.mine:not(.deleted)')].at(-1);
      const receipt = latestMine?.querySelector('.message-bubble-meta > i.seen, .message-bubble-meta > i.sent');
      if (receipt) {
        const seen = Number(conversation.other_last_read_message_id || 0) >= Number(latestMine.dataset.messageId);
        receipt.className = seen ? 'seen' : 'sent';
        receipt.textContent = seen ? (conversation.is_group ? 'Seen by all' : 'Seen') : 'Sent';
        receipt.title = readReceiptLabel(conversation, Number(latestMine.dataset.messageId));
      }
      if (forceBottom) threadMessages.scrollTop = threadMessages.scrollHeight;
      armRemoteTypingExpiry();
      return;
    }

    if (renderedConversationId !== Number(conversation.id)) {
      linkPreviews.close(true);
      threadMessages.replaceChildren();
      renderedMessageKeys.clear();
    }
    const wanted = [];
    const messageIds = new Set(messages.map((message) => Number(message.id)));
    for (const id of renderedMessageKeys.keys()) if (!messageIds.has(id)) renderedMessageKeys.delete(id);
    renderedConversationId = Number(conversation.id);
    renderedThreadKey = nextThreadKey;
    if (messages.length === 0) {
      const empty = element('div', 'message-thread-state compact');
      const canStartConversation = canSendMessages && conversation.other_active && !conversation.blocked_by_me && !conversation.blocked_for_me;
      empty.append(element('span', '', '✉'), element('strong', '', canStartConversation ? 'Start the conversation' : 'No messages yet'), element('small', '', canStartConversation ? 'Messages you send will appear here.' : 'Messages sent to this conversation will appear here.'));
      wanted.push(empty);
    } else {
      let lastDay = '';
      let latestMine = null;
      messages.forEach((message) => {
        const day = readableDay(message.created_at);
        if (day !== lastDay) {
          const separator = element('div', 'message-date-separator');
          separator.dataset.liveKey = `message-day:${day}`;
          separator.append(element('span', '', day));
          wanted.push(separator);
          lastDay = day;
        }
        const existingRow = threadMessages.querySelector(`[data-message-id="${Number(message.id)}"]`);
        const messageKey = JSON.stringify([message, state.link_previews_enabled, canEditMessages, canDeleteMessages, conversation.other_active,
          conversation.blocked_by_me, conversation.blocked_for_me]);
        if (existingRow && renderedMessageKeys.get(Number(message.id)) === messageKey) {
          wanted.push(existingRow);
          if (message.is_mine && !message.is_deleted) latestMine = { message };
          return;
        }
        renderedMessageKeys.set(Number(message.id), messageKey);
        if (message.is_system) {
          const notice = element('article', `message-system-notice${message.system_event === 'group_closed' ? ' is-closed' : ''}`);
          notice.dataset.messageId = String(message.id);
          notice.dataset.systemEvent = message.system_event;
          notice.id = `private-message-${message.id}`;
          const mark = element('span', 'message-system-mark', message.system_event === 'group_closed' ? '×' : 'i');
          mark.setAttribute('aria-hidden', 'true');
          const text = element('span', 'message-system-copy', message.body);
          const time = element('time', '', new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit' }).format(new Date(message.created_at)));
          time.dateTime = message.created_at;
          time.title = readableTime(message.created_at);
          notice.append(mark, text, time);
          wanted.push(notice);
          return;
        }
        const row = element('article', `message-bubble-row${message.is_mine ? ' mine' : ''}${message.is_deleted ? ' deleted' : ''}`);
        row.dataset.messageId = String(message.id);
        row.id = `private-message-${message.id}`;
        if (messageSelectionToggle && !message.is_deleted) {
          const label = element('label', 'message-select-control');
          label.hidden = true;
          const checkbox = element('input');
          checkbox.type = 'checkbox'; checkbox.value = String(message.id); checkbox.dataset.messageSelect = '';
          checkbox.setAttribute('aria-label', `Select message from ${message.is_mine ? 'you' : (message.sender_name || 'Former user')} at ${readableTime(message.created_at)}`);
          label.append(checkbox);
          row.append(label);
        }
        const bubble = element('div', 'message-bubble');
        if (conversation.is_group && !message.is_mine) bubble.append(element('strong', 'message-group-author', message.sender_name || 'Former user'));
        if (message.is_forwarded && !message.is_deleted) bubble.append(element('small', 'message-forwarded-label', '↪ Forwarded'));
        let replyButton = null;
        let editButton = null;
        let deleteButton = null;
        if (canSendMessages && conversation.other_active && !conversation.blocked_by_me && !conversation.blocked_for_me && !message.is_deleted) {
          replyButton = element('button', 'message-reply-button', '↩ Reply');
          replyButton.type = 'button';
          replyButton.dataset.replyMessage = String(message.id);
          replyButton.setAttribute('aria-label', `Reply to ${messageAuthor(message)}`);
        }
        if (message.is_mine && !message.is_deleted) {
          if (canEditMessages) {
            editButton = element('button', 'message-edit-button', 'Edit');
            editButton.type = 'button';
            editButton.dataset.editMessage = String(message.id);
            editButton.setAttribute('aria-label', 'Edit this message');
          }
          if (canDeleteMessages) {
            deleteButton = element('button', 'message-delete-button', 'Delete');
            deleteButton.type = 'button';
            deleteButton.dataset.deleteMessage = String(message.id);
            deleteButton.setAttribute('aria-label', 'Delete this message for everyone in the conversation');
          }
        }
        if (!message.is_deleted && message.reply_to_message_id) {
          const quote = element('button', 'message-reply-quote');
          quote.type = 'button';
          quote.dataset.jumpMessage = String(message.reply_to_message_id);
          quote.setAttribute('aria-label', 'Go to the message being replied to');
          const quoteName = Number(message.reply_sender_user_id) === Number(state.current_user_id)
            ? 'You'
            : (message.reply_sender_name || 'Former user');
          const quoteBody = message.reply_is_deleted
            ? 'Original message deleted'
            : (messageExcerpt(message.reply_body)
              || (message.reply_has_image ? attachmentLabel(message.reply_image_mime_type, message.reply_image_original_name, message.reply_image_expired) : 'Message unavailable'));
          quote.append(element('strong', '', quoteName), element('small', '', quoteBody));
          bubble.append(quote);
        }
        if (!message.is_deleted && message.has_image) {
          if (message.image_available) {
            const mime = String(message.image_mime_type || '').toLowerCase();
            const isImage = supportedImageTypes.has(mime);
            const isAudio = mime.startsWith('audio/');
            const isVideo = mime.startsWith('video/');
            const link = element('a', isImage ? 'message-image-link' : 'message-file-link');
            link.href = hub.url(`/api/messages/attachments/${Number(message.image_id)}`);
            link.title = `${message.image_original_name || 'Private attachment'} · ${readableImageExpiry(message.image_expires_at)}`;
            if (isImage) {
              link.target = '_blank';
              link.rel = 'noopener';
              const image = element('img');
              image.src = link.href;
              image.alt = message.image_original_name
                ? `Private image: ${message.image_original_name}`
                : `Private image from ${messageAuthor(message)}`;
              image.loading = 'lazy';
              image.decoding = 'async';
              link.append(image, element('span', 'message-image-expiry', readableImageExpiry(message.image_expires_at)));
            } else if (isAudio || isVideo) {
              const player = window.ERCHubLinkPreviews.createMediaEmbed({
                kind: isAudio ? 'audio' : 'video', src: link.href,
                label: isAudio ? 'Audio' : 'Video',
              }, { label: message.image_original_name || 'Private attachment', sourceUrl: link.href });
              player.append(element('small', 'hub-media-embed-expiry', readableImageExpiry(message.image_expires_at)));
              bubble.append(player);
            } else {
              link.setAttribute('download', message.image_original_name || 'attachment');
              link.append(
                element('span', 'message-file-icon', '📎'),
                element('span', 'message-file-name', message.image_original_name || 'Private attachment'),
                element('small', 'message-file-detail', `${readableFileSize(message.image_byte_size)} · ${readableImageExpiry(message.image_expires_at)}`)
              );
            }
            if (!isAudio && !isVideo) bubble.append(link);
          } else {
            const expired = element('span', 'message-image-expired');
            const label = attachmentLabel(message.image_mime_type, message.image_original_name, true);
            expired.append(element('span', '', label === 'Expired image' ? '▧' : '📎'), element('small', '', `${label.replace(/^Expired /, '').replace(/^./, (letter) => letter.toUpperCase())} expired — permanently removed after ${readableDuration(imageLifetimeSeconds)}`));
            bubble.append(expired);
          }
        }
        if (message.is_deleted || message.body) {
          const body = element('p');
          if (message.is_deleted) body.textContent = 'Message deleted';
          else if (state.link_previews_enabled) {
            window.ERCHubLinkPreviews.linkifyPlainText(body, message.body, 'message-preview-link');
          } else body.textContent = message.body;
          bubble.append(body);
          if (!message.is_deleted && state.link_previews_enabled) {
            const links = [...body.querySelectorAll('a[href]')];
            const mediaLinks = links.filter((link) => window.ERCHubLinkPreviews.mediaDescriptor(link.href));
            const previewLinks = mediaLinks.length ? mediaLinks.slice(0, 3) : links.slice(0, 1);
            if (previewLinks.length) {
              const host = element('div', 'message-preview-host');
              host.dataset.liveKey = 'message-preview';
              host.dataset.messageMedia = JSON.stringify(previewLinks.map((link) => link.href));
              bubble.append(host);
              if (existingRow?.querySelector('[data-message-media]')?.dataset.messageMedia !== host.dataset.messageMedia) {
                previewLinks.forEach((link) => linkPreviews.inline(host, link));
              }
            }
          }
        }
        const meta = element('span', 'message-bubble-meta');
        const time = element('time', '', new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit' }).format(new Date(message.created_at)));
        time.dateTime = message.created_at;
        meta.append(time);
        if (message.edited_at && !message.is_deleted) {
          const edited = element('i', 'message-edited', 'Edited');
          edited.title = `Edited ${readableTime(message.edited_at)}`;
          meta.append(edited);
        }
        if (!message.is_deleted) {
          const hasLikes = Number(message.like_count || 0) > 0;
          const likeButton = element(canSendMessages ? 'button' : 'span', `message-like-button${hasLikes ? ' has-likes' : ''}${message.liked_by_me ? ' is-liked' : ''}${canSendMessages ? '' : ' is-readonly'}`);
          const likeCountLabel = `${message.like_count || 0} ${Number(message.like_count) === 1 ? 'like' : 'likes'}`;
          if (canSendMessages) {
            likeButton.type = 'button';
            likeButton.dataset.likeMessage = String(message.id);
            likeButton.setAttribute('aria-pressed', message.liked_by_me ? 'true' : 'false');
            likeButton.setAttribute('aria-label', `${message.liked_by_me ? 'Unlike' : 'Like'} this message${hasLikes ? `; ${likeCountLabel}` : ''}`);
            likeButton.title = `${hasLikes ? `${likeCountLabel} · ` : ''}${message.liked_by_me ? 'You liked this message. Click to remove your like.' : 'Click to like this message.'}`;
          } else {
            likeButton.setAttribute('role', 'img');
            likeButton.setAttribute('aria-label', likeCountLabel);
          }
          likeButton.insertAdjacentHTML('beforeend', '<svg class="message-like-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M8 10.25 11.8 3.6a2 2 0 0 1 3.7 1.3L14.6 9H19a2.5 2.5 0 0 1 2.4 3.2l-1.8 6.7a2.8 2.8 0 0 1-2.7 2.1H8Z"/><path d="M3.5 10.25H8V21H3.5A1.5 1.5 0 0 1 2 19.5v-7.75a1.5 1.5 0 0 1 1.5-1.5Z"/></svg>');
          if (message.like_count) likeButton.append(element('span', '', String(message.like_count)));
          if (canSendMessages || hasLikes) meta.append(likeButton);
          if (!message.is_mine) {
            const reportButton = element('button', 'message-report-button', message.reported_by_me ? 'Reported' : 'Report');
            reportButton.type = 'button';
            reportButton.dataset.reportMessage = String(message.id);
            reportButton.disabled = Boolean(message.reported_by_me);
            reportButton.setAttribute('aria-label', message.reported_by_me ? 'Message already reported' : 'Report this message');
            meta.append(reportButton);
          }
        }
        if (replyButton) meta.append(replyButton);
        if (canSendMessages && !message.is_deleted && (!message.has_image || message.image_available)) {
          const forwardButton = element('button', 'message-forward-button', '↪ Forward');
          forwardButton.type = 'button';
          forwardButton.dataset.forwardMessage = String(message.id);
          meta.append(forwardButton);
        }
        if (editButton) meta.append(editButton);
        if (deleteButton) meta.append(deleteButton);
        bubble.append(meta);
        row.append(bubble);
        wanted.push(row);
        if (message.is_mine && !message.is_deleted) latestMine = { message };
      });
      threadUpdater.children(threadMessages, wanted);
      threadMessages.querySelectorAll('.message-bubble-meta > i.seen, .message-bubble-meta > i.sent').forEach((receipt) => {
        if (Number(receipt.closest('[data-message-id]')?.dataset.messageId) !== Number(latestMine?.message.id)) receipt.remove();
      });
      if (latestMine) {
        const seen = Number(conversation.other_last_read_message_id || 0) >= Number(latestMine.message.id);
        const meta = threadMessages.querySelector(`[data-message-id="${latestMine.message.id}"] .message-bubble-meta`);
        const receipt = meta.querySelector('i.seen, i.sent') || element('i');
        receipt.className = seen ? 'seen' : 'sent';
        receipt.textContent = seen ? (conversation.is_group ? 'Seen by all' : 'Seen') : 'Sent';
        receipt.title = readReceiptLabel(conversation, Number(latestMine.message.id));
        if (receipt.parentElement !== meta) meta.append(receipt);
      }
    }
    if (!messages.length) threadUpdater.children(threadMessages, wanted);
    syncMessageSelection();
    hub.siteEditor?.refreshText(threadMessages);

    window.requestAnimationFrame(() => {
      if (forceBottom || wasNearBottom) threadMessages.scrollTop = threadMessages.scrollHeight;
    });
    armRemoteTypingExpiry();
    resizeComposer();
  }

  async function markActiveRead(data) {
    if (historyMessageId && activeConversationId === linkedConversationId) return;
    const conversation = data?.conversation;
    if (!conversation || !data.last_message_id) return;
    if (Number(data.last_message_id) <= Number(conversation.last_read_message_id || 0)) return;
    try {
      const response = await hub.api(`/api/messages/${activeConversationId}/read`, { method: 'POST', body: {} });
      conversation.last_read_message_id = Number(response.last_read_message_id || data.last_message_id);
      updateUnreadCounts(response.unread_count || 0);
      const row = state.conversations.find((item) => Number(item.id) === activeConversationId);
      if (row) row.unread_count = 0;
      renderInbox();
    } catch {
      // A failed receipt never prevents the conversation itself from being read.
    }
  }

  function clearMessageFocus() {
    notificationMessageId = 0;
    historyMessageId = 0;
    searchContext.hidden = true;
  }

  async function openConversation(id, { forceBottom = false, silent = false } = {}) {
    if (!Number.isInteger(id) || id <= 0 || threadLoading) return;
    if (messageSelectionBusy && id !== activeConversationId) return;
    const changingConversation = id !== activeConversationId;
    if (id !== linkedConversationId) clearMessageFocus();
    searchContext.hidden = !historyMessageId;
    if (changingConversation) {
      setMessageSelection(false, false);
      stopLocalTyping();
      stopViewing();
      if (editingMessage) finishEditing({ restoreDraft: false });
      clearReply();
      clearImageDraft('thread');
    }
    activeConversationId = id;
    root.classList.add('thread-open');
    if (changingConversation || !silent) renderInbox();
    const conversationUrl = hub.url(`/messages?conversation=${id}`);
    const focusQuery = notificationMessageId ? `&message=${notificationMessageId}` : (historyMessageId ? `&_find=messages:${historyMessageId}` : '');
    const targetUrl = conversationUrl + focusQuery;
    if (window.location.href !== targetUrl) window.history.replaceState({}, '', targetUrl);
    if (!silent && !activeDetail) {
      showThreadState('…', 'Opening conversation…', 'Your private messages are loading.');
    }
    threadLoading = true;
    searchLatest.disabled = true;
    try {
      const endpoint = `/api/messages/${id}`;
      let response = await hub.api(historyMessageId ? `${endpoint}?around=${historyMessageId}` : endpoint);
      if (notificationMessageId && !messageFocusRevealed
          && !response.data.messages.some(message => Number(message.id) === notificationMessageId)) {
        try {
          response = await hub.api(`${endpoint}?around=${notificationMessageId}`);
          historyMessageId = notificationMessageId;
          searchContextLabel.textContent = 'Viewing an earlier message';
          searchContext.hidden = false;
        } catch (error) {
          if (error.status !== 422) throw error;
          response = await hub.api(endpoint);
          clearMessageFocus();
          window.history.replaceState({}, '', conversationUrl);
          hub.toast('Message unavailable', 'Showing the latest messages in this conversation.', 'error');
        }
      }
      if (id !== activeConversationId) return;
      renderThread(response.data, { forceBottom });
      const focusId = notificationMessageId || historyMessageId;
      if (focusId && !messageFocusRevealed) {
        messageFocusRevealed = true;
        window.requestAnimationFrame(() => {
          if (id !== activeConversationId || !root.classList.contains('thread-open')) return;
          if (notificationMessageId === focusId) {
            const row = threadMessages.querySelector(`[data-message-id="${focusId}"]`);
            const message = row?.querySelector('.message-bubble') ?? row;
            if (message) hub.highlightNotificationEntry(message, { liftDuration: 2000, beams: false });
          } else if (historyMessageId === focusId) hub.revealSearchTarget?.();
        });
      }
      if (!silent && response.data?.conversation) rememberConversation(id);
      startViewing(id);
      await markActiveRead(response.data);
    } catch (error) {
      if (error.status === 403 || error.status === 404) forgetConversation(id);
      if (id === activeConversationId && activeDetail?.conversation?.is_group && /not available to your account/i.test(error.message || '')) {
        forgetConversation(id);
        stopLocalTyping(); stopViewing();
        activeConversationId = 0; activeDetail = null;
        if (editingMessage) finishEditing({ restoreDraft: false });
        clearReply(); clearImageDraft('thread');
        if (messageInput) messageInput.value = '';
        if (groupDialog?.open && managingGroupId === id) hub.closeDialog(groupDialog);
        showThreadState('✉', 'Group no longer available', 'You are no longer a member of this group.', canStartMessages);
        state.conversations = (state.conversations || []).filter(item => Number(item.id) !== id);
        renderInbox();
        window.history.replaceState({}, '', hub.url('/messages'));
      }
      if (!silent) showThreadState('!', 'Conversation unavailable', error.message || 'This conversation could not be opened.');
    } finally {
      threadLoading = false;
      searchLatest.disabled = false;
    }
  }

  async function refreshInbox() {
    if (inboxLoading || document.visibilityState === 'hidden') return;
    inboxLoading = true;
    try {
      const response = await hub.api('/api/messages');
      const previousContent = inboxContentKey(state.conversations);
      state.conversations = response.data.conversations || [];
      state.users = response.data.users || state.users;
      cacheInboxPresence();
      state.link_previews_enabled = response.data.link_previews_enabled !== false;
      if (response.data.action_settings) {
        state.action_settings = response.data.action_settings;
        const previouslyCanEdit = canEditMessages;
        const previouslyCanDelete = canDeleteMessages;
        canEditMessages = accountCanEditMessages && state.action_settings.allow_edit !== false;
        canDeleteMessages = accountCanDeleteMessages && state.action_settings.allow_delete !== false;
        if (!canEditMessages && editingMessage) {
          finishEditing({ restoreDraft: true });
          hub.toast('Message editing turned off', 'Your edit was not saved. Your previous draft has been restored.');
        }
        if (!canSendMessages && !canDeleteMessages && messageSelectionActive) setMessageSelection(false);
        if (activeDetail && (previouslyCanEdit !== canEditMessages || previouslyCanDelete !== canDeleteMessages)) renderThread(activeDetail);
      }
      updateReportCount(response.data.open_report_count || 0);
      if (response.data.group_creation) {
        groupsOnApproval = response.data.group_creation.requests_enabled === true;
        syncGroupCreationPolicy();
      }
      if (Array.isArray(response.data.group_requests)) {
        state.group_requests = response.data.group_requests;
        renderGroupRequests();
      }
      if (response.data.image_settings) {
        state.image_settings = response.data.image_settings;
        imageUploadsEnabled = state.image_settings.enabled !== false;
        maximumImageBytes = Math.max(1, Math.min(30 * 1024 * 1024, Number(state.image_settings.max_bytes || (5 * 1024 * 1024))));
        maximumFiles = Math.max(1, Math.min(10, Number(state.image_settings.max_files || 10)));
        maximumTotalBytes = Math.max(1, Math.min(30 * 1024 * 1024, Number(state.image_settings.max_total_bytes || (30 * 1024 * 1024))));
        imageLifetimeSeconds = Math.max(60, Number(state.image_settings.lifetime_seconds || (2 * 24 * 60 * 60)));
      }
      updateUnreadCounts(response.data.unread_count || 0);
      if (previousContent === inboxContentKey(state.conversations)) syncTypingIndicators();
      else renderInbox();
      if (messageAdminDialog?.open && activeMessageAdminTab === 'groups') await loadAdminGroups({ silent: true });
    } catch {
      // Background refresh is intentionally quiet; foreground actions report errors.
    } finally {
      inboxLoading = false;
    }
  }

  async function refreshThread() {
    if (!activeConversationId || threadLoading || sending || document.visibilityState === 'hidden') return;
    await openConversation(activeConversationId, { silent: true });
  }

  async function refreshLiveMessages() {
    liveRefreshQueued = true;
    if (liveRefreshRunning) return;
    liveRefreshRunning = true;
    try {
      while (liveRefreshQueued) {
        liveRefreshQueued = false;
        if (document.visibilityState === 'hidden') {
          liveRefreshQueued = true;
          break;
        }
        if (sending || inboxLoading || threadLoading) {
          liveRefreshQueued = true;
          await new Promise((resolve) => window.setTimeout(resolve, 120));
          continue;
        }
        await refreshInbox();
        await refreshThread();
      }
    } finally {
      liveRefreshRunning = false;
      if (liveRefreshQueued && document.visibilityState === 'visible') refreshLiveMessages();
    }
  }

  function updateComposerState() {
    if (!sendButton) return;
    const hasMessage = Boolean(messageInput?.value.trim());
    const hasImage = imageDrafts.thread.files.length > 0;
    const existingImage = Boolean(editingMessage?.has_image);
    sendButton.disabled = Boolean(
      sending
      || !activeConversationId
      || (editingMessage ? !canEditMessages : (!canSendMessages || !activeDetail?.conversation?.other_active || activeDetail?.conversation?.blocked_by_me || activeDetail?.conversation?.blocked_for_me))
      || (editingMessage ? (!hasMessage && !existingImage) : (!hasMessage && !hasImage))
    );
    if (messageInput) messageInput.readOnly = sending;
    syncAttachmentDraftControls('thread');
    syncMessageSelection();
  }

  function resizeComposer() {
    if (!messageInput) return;
    messageInput.style.height = 'auto';
    messageInput.style.height = `${Math.min(128, Math.max(42, messageInput.scrollHeight))}px`;
  }

  composer?.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (editingMessage ? !canEditMessages : !canSendMessages) return;
    const message = messageInput?.value.trim() || '';
    const files = imageDrafts.thread.files.map((entry) => entry.file);
    const hasContent = editingMessage ? Boolean(message || editingMessage.has_image) : Boolean(message || files.length);
    if (!hasContent || !activeConversationId || sending) return;
    stopLocalTyping();
    sending = true;
    updateComposerState();
    try {
      if (editingMessage) {
        const editedMessageId = Number(editingMessage.id);
        const response = await hub.api(`/api/messages/${activeConversationId}/messages/${editedMessageId}/edit`, {
          method: 'POST',
          body: { message },
        });
        finishEditing({ restoreDraft: true });
        renderThread(response.data);
        await refreshInbox();
        hub.toast(response.changed ? 'Message edited' : 'No changes to save', response.changed ? 'Both people can now see the updated message.' : 'The message already had that wording.');
        messageInput?.focus();
        return;
      }
      let requestBody;
      if (files.length) {
        requestBody = new FormData();
        requestBody.set('MAX_FILE_SIZE', String(maximumImageBytes));
        requestBody.set('message', message);
        if (replyingTo) requestBody.set('reply_to_message_id', String(Number(replyingTo.id)));
        appendDraftAttachments(requestBody, files);
      } else {
        requestBody = { message, reply_to_message_id: replyingTo ? Number(replyingTo.id) : null };
      }
      const response = await hub.api(`/api/messages/${activeConversationId}`, {
        method: 'POST',
        body: requestBody,
      });
      messageInput.value = '';
      clearMessageFocus();
      window.history.replaceState({}, '', hub.url(`/messages?conversation=${activeConversationId}`));
      clearImageDraft('thread');
      clearReply();
      renderThread(response.data, { forceBottom: true });
      await refreshInbox();
      messageInput.focus();
    } catch (error) {
      hub.toast(editingMessage ? 'Message not edited' : 'Message not sent', error.message, 'error', 5000);
      updateLocalTyping();
    } finally {
      sending = false;
      updateComposerState();
      resizeComposer();
    }
  });

  root.querySelector('[data-thread-clear]')?.addEventListener('click', async () => {
    if (!activeConversationId) return;
    stopLocalTyping();
    const conversation = activeDetail?.conversation;
    const accepted = await hub.confirm({
      title: `Clear chat${conversation?.other_name ? ` with ${conversation.other_name}` : ''}?`,
      message: 'This removes the existing messages from your view only. The chat stays in your inbox and other members keep their copies.',
      confirmLabel: 'Clear my chat',
      danger: true,
    });
    if (!accepted) return;
    try {
      const response = await hub.api(`/api/messages/${activeConversationId}/clear`, { method: 'POST', body: {} });
      if (notificationMessageId || historyMessageId) {
        clearMessageFocus();
        window.history.replaceState({}, '', hub.url(`/messages?conversation=${activeConversationId}`));
      }
      if (editingMessage) finishEditing({ restoreDraft: false });
      clearReply();
      if (messageInput) messageInput.value = '';
      clearImageDraft('thread');
      const row = (state.conversations || []).find((item) => Number(item.id) === activeConversationId);
      if (row) {
        row.last_message_id = null;
        row.last_sender_user_id = null;
        row.last_message = '';
        row.last_message_at = null;
        row.last_message_deleted = false;
        row.history_cleared = true;
        row.unread_count = 0;
        row.cleared_through_message_id = Number(response.cleared_through_message_id || 0);
      }
      if (activeDetail) {
        activeDetail.messages = [];
        activeDetail.last_message_id = 0;
        activeDetail.conversation.cleared_through_message_id = Number(response.cleared_through_message_id || 0);
        renderThread(activeDetail, { forceBottom: true });
      }
      updateUnreadCounts(response.unread_count || 0);
      renderInbox();
      await refreshInbox();
      messageInput?.focus();
      hub.toast('Chat cleared', 'The chat remains in your inbox; only your existing history was cleared.');
    } catch (error) {
      hub.toast('Chat not cleared', error.message, 'error', 5000);
    }
  });

  root.querySelector('[data-thread-delete]')?.addEventListener('click', async () => {
    if (!activeConversationId) return;
    stopLocalTyping();
    const conversation = activeDetail?.conversation;
    const accepted = await hub.confirm({
      title: `Delete chat${conversation?.other_name ? ` with ${conversation.other_name}` : ''}?`,
      message: 'This removes the chat and its existing history from your inbox only. Other members keep their copies. A future message will make the chat reappear. To stop receiving group messages, use Leave group.',
      confirmLabel: 'Delete my chat',
      danger: true,
    });
    if (!accepted) return;
    try {
      const deletingConversationId = activeConversationId;
      const response = await hub.api(`/api/messages/${deletingConversationId}/delete`, { method: 'POST', body: {} });
      forgetConversation(deletingConversationId);
      stopViewing();
      if (editingMessage) finishEditing({ restoreDraft: false });
      state.conversations = (state.conversations || []).filter((item) => Number(item.id) !== deletingConversationId);
      updateUnreadCounts(response.unread_count || 0);
      activeConversationId = 0;
      activeDetail = null;
      clearReply();
      if (messageInput) messageInput.value = '';
      clearImageDraft('thread');
      renderInbox();
      root.classList.remove('thread-open');
      window.history.replaceState({}, '', hub.url('/messages'));
      showThreadState('✉', 'Chat deleted', 'It has been removed from your inbox only. A new message will make it available again.', true);
      hub.toast('Chat deleted', 'Other members’ copies were not changed.');
    } catch (error) {
      hub.toast('Chat not deleted', error.message, 'error', 5000);
    }
  });

  blockButton?.addEventListener('click', async () => {
    const conversation = activeDetail?.conversation;
    if (!conversation || !activeConversationId) return;
    const nextBlocked = !conversation.blocked_by_me;
    if (nextBlocked && !await hub.confirm({
      title: `Block ${conversation.other_name || 'this person'}?`,
      message: 'Neither of you will be able to send new messages to the other. Your existing chat stays visible and you can unblock them here at any time.',
      confirmLabel: 'Block person',
      danger: true,
    })) return;
    blockButton.disabled = true;
    try {
      const response = await hub.api(`/api/messages/${activeConversationId}/block`, { method: 'POST', body: { blocked: nextBlocked } });
      stopLocalTyping();
      if (editingMessage) finishEditing({ restoreDraft: true });
      clearReply();
      renderThread(response.data);
      await refreshInbox();
      hub.toast(nextBlocked ? 'Person blocked' : 'Person unblocked', nextBlocked ? 'New messages between you are paused.' : 'New messages can be sent again.');
    } catch (error) {
      hub.toast('Block setting not changed', error.message, 'error', 5000);
    } finally {
      blockButton.disabled = false;
    }
  });

  function openMessageReport(messageId) {
    const message = (activeDetail?.messages || []).find((item) => Number(item.id) === Number(messageId));
    if (!message || message.is_deleted || message.is_mine || message.reported_by_me || !reportDialog || !reportForm) return;
    reportingMessageId = Number(message.id);
    reportForm.reset();
    if (reportExcerpt) reportExcerpt.textContent = attachmentDescription(message, 'Attachment');
    hub.showDialog(reportDialog);
    window.setTimeout(() => reportReason?.focus(), 40);
  }

  reportDialog?.querySelectorAll('[data-report-close]').forEach((button) => button.addEventListener('click', () => hub.closeDialog(reportDialog)));
  reportDialog?.addEventListener('close', () => { reportingMessageId = 0; });
  reportForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (!reportingMessageId || !activeConversationId || !reportReason?.value.trim()) return;
    reportSubmit.disabled = true;
    try {
      const response = await hub.api(`/api/messages/${activeConversationId}/messages/${reportingMessageId}/report`, {
        method: 'POST', body: { reason: reportReason.value.trim() },
      });
      hub.closeDialog(reportDialog);
      renderThread(response.data);
      hub.toast(response.created ? 'Message reported' : 'Already reported', response.created ? 'An Administrator can now review your report.' : 'You have already reported this message.');
    } catch (error) {
      hub.toast('Report not sent', error.message, 'error', 5000);
    } finally {
      reportSubmit.disabled = false;
    }
  });

  async function loadAdminReports() {
    if (!isMessageAdmin || !reportsList || adminReportReviews) return;
    const request = ++adminReportsLoad;
    reportsList.replaceChildren(element('p', 'message-reports-empty', 'Loading Reports…'));
    try {
      const response = await hub.api('/api/messages/reports');
      if (request !== adminReportsLoad) return;
      reportsList.replaceChildren();
      updateReportCount(response.open_count ?? response.data.length);
      if (!response.data.length) {
        reportsList.append(element('p', 'message-reports-empty', 'No messages are awaiting review.'));
        return;
      }
      response.data.forEach((report) => {
        const card = element('article', 'message-report-card');
        card.append(
          element('strong', '', `Message from ${report.sender_name || 'Former user'}`),
          element('small', '', `Reported by ${report.reporter_name || 'a user'} · ${readableTime(report.created_at)}`),
          element('blockquote', '', report.message_snapshot || 'Attachment only'),
          element('p', '', report.reason)
        );
        const reviewed = element('button', 'button ghost', 'Mark Reviewed');
        reviewed.type = 'button';
        reviewed.addEventListener('click', async () => {
          reviewed.disabled = true;
          adminReportReviews++;
          adminReportsLoad++;
          try {
            const result = await hub.api(`/api/messages/reports/${Number(report.id)}/review`, { method: 'POST', body: {} });
            updateReportCount(result.open_count);
            card.remove();
            if (!reportsList.querySelector('.message-report-card')) reportsList.append(element('p', 'message-reports-empty', 'No messages are awaiting review.'));
            hub.toast('Report reviewed', 'The report has been removed from the pending list.');
          } catch (error) {
            reviewed.disabled = false;
            hub.toast('Report not updated', error.message, 'error', 5000);
          } finally {
            adminReportReviews--;
          }
        });
        card.append(reviewed);
        reportsList.append(card);
      });
    } catch (error) {
      if (request === adminReportsLoad) reportsList.replaceChildren(element('p', 'message-reports-empty', error.message));
    }
  }

  function renderAdminGroups() {
    if (!adminGroupsList) return;
    const query = (adminGroupsSearch.value || '').trim().toLowerCase();
    const status = adminGroupsStatus.value;
    const groups = adminGroupsState.groups.filter(group => (status === 'all' || group.is_closed === (status === 'closed'))
      && [group.group_name, group.owner_name, ...(group.members || []).flatMap(member => [member.display_name, member.username])].join(' ').toLowerCase().includes(query));
    const wanted = groups.map(group => {
      const card = element('article', `message-admin-group-card${group.is_closed ? ' is-closed' : ''}`);
      card.dataset.liveKey = `admin-group:${group.id}`;
      card.dataset.adminGroupId = String(group.id);
      const copy = element('div', 'message-group-request-copy');
      const heading = element('div', 'message-admin-group-heading');
      heading.append(element('strong', '', group.group_name), element('span', 'message-admin-group-status', group.is_closed ? 'Closed' : 'Active'));
      copy.append(heading, element('small', '', `Owner: ${group.owner_name} · ${group.member_count} Members · ${group.message_count} Messages`));
      const names = (group.members || []).map(member => member.display_name || member.username);
      copy.append(element('p', '', names.length > 6 ? `${names.slice(0, 6).join(', ')} +${names.length - 6} More` : names.join(', ')));
      const manage = element('button', 'button small primary', 'Manage');
      manage.type = 'button'; manage.dataset.manageGroup = String(group.id);
      manage.setAttribute('aria-label', `Manage ${group.group_name}`);
      card.append(copy, manage);
      return card;
    });
    if (!wanted.length) {
      const empty = element('div', 'message-list-empty compact'); empty.dataset.liveKey = 'admin-groups-empty';
      empty.append(element('strong', '', 'No Matching Groups'), element('small', '', 'Try another name or group status.'));
      wanted.push(empty);
    }
    messageAdminDialog.querySelector('[data-admin-group-total]').textContent = `${groups.length} of ${adminGroupsState.groups.length} Groups`;
    groupRequestsUpdater.children(adminGroupsList, wanted);
  }

  async function loadAdminGroups({ silent = false } = {}) {
    if (!isMessageAdmin || !adminGroupsList) return false;
    if (adminGroupsLoading) return adminGroupsLoading;
    adminGroupsLoading = (async () => {
      if (!adminGroupsLoaded) adminGroupsList.replaceChildren(element('p', 'message-group-help', 'Loading Groups…'));
      try {
        const response = await hub.api('/api/messages/admin/groups');
        if (!Array.isArray(response.data?.groups) || !Array.isArray(response.data?.accounts)) throw new Error('Group details could not be loaded. Please try again.');
        adminGroupsState = response.data;
        adminGroupsLoaded = true;
        renderAdminGroups();
        // An open editor is a draft. Background updates must never replace it.
        return true;
      } catch (error) {
        if (!silent || !adminGroupsLoaded) {
          const retry = element('button', 'button ghost', 'Retry Loading Groups'); retry.type = 'button';
          retry.addEventListener('click', () => loadAdminGroups());
          adminGroupsList.replaceChildren(element('p', 'message-group-help', error.message), retry);
        }
        return false;
      } finally { adminGroupsLoading = null; }
    })();
    return adminGroupsLoading;
  }
  adminGroupsSearch?.addEventListener('input', renderAdminGroups);
  adminGroupsStatus?.addEventListener('change', renderAdminGroups);
  adminGroupsList?.addEventListener('click', event => {
    const id = Number(event.target.closest('[data-manage-group]')?.dataset.manageGroup);
    const group = adminGroupsState.groups.find(item => Number(item.id) === id);
    if (group) openGroupEditor(group, true);
  });

  function selectMessageAdminTab(key, { focus = false, animate = true } = {}) {
    if (!isMessageAdmin || !messageAdminDialog) return;
    const tab = messageAdminTabs.find(item => item.dataset.messageAdminTab === key);
    if (!tab) return;
    const changed = activeMessageAdminTab !== key;
    activeMessageAdminTab = key;
    messageAdminTabs.forEach(item => {
      const selected = item === tab;
      item.setAttribute('aria-selected', String(selected));
      item.classList.toggle('is-active', selected);
      item.tabIndex = selected ? 0 : -1;
    });
    messageAdminPanels.forEach(panel => {
      const active = panel.dataset.messageAdminPanel === key;
      panel.hidden = !active;
      if (active && changed && animate && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        panel.animate([{ opacity: 0, transform: 'translateY(4px)' }, { opacity: 1, transform: 'none' }], { duration: 180, easing: 'ease-out' });
      }
    });
    if (focus) tab.focus({ preventScroll: true });
    if (key === 'reports') {
      loadAdminReports();
    } else if (key === 'groups') loadAdminGroups();
    else renderGroupRequests();
  }

  function openMessageAdmin(key = activeMessageAdminTab) {
    if (!isMessageAdmin || !messageAdminDialog) return;
    selectMessageAdminTab(key, { animate: false });
    hub.showDialog(messageAdminDialog);
    refreshInbox();
  }
  messageAdminButton?.addEventListener('click', () => openMessageAdmin());
  messageAdminDialog?.querySelectorAll('[data-message-admin-close]').forEach(button => button.addEventListener('click', () => hub.closeDialog(messageAdminDialog)));
  messageAdminTabs.forEach((tab, index) => {
    tab.addEventListener('click', () => selectMessageAdminTab(tab.dataset.messageAdminTab));
    tab.addEventListener('keydown', event => {
      const next = event.key === 'ArrowRight' ? (index + 1) % messageAdminTabs.length
        : event.key === 'ArrowLeft' ? (index + messageAdminTabs.length - 1) % messageAdminTabs.length
          : event.key === 'Home' ? 0 : event.key === 'End' ? messageAdminTabs.length - 1 : null;
      if (next === null) return;
      event.preventDefault();
      selectMessageAdminTab(messageAdminTabs[next].dataset.messageAdminTab, { focus: true });
    });
  });

  threadMessages?.addEventListener('click', async (event) => {
    if (messageSelectionActive) {
      if (event.target.closest('a, button, input, label, audio, video, [contenteditable]')) return;
      const row = event.target.closest('[data-message-id]');
      const message = activeDetail?.messages?.find(item => Number(item.id) === Number(row?.dataset.messageId));
      if (message && selectableMessage(message) && !messageSelectionBusy && window.getSelection()?.isCollapsed !== false) {
        toggleMessageSelection(message);
      }
      return;
    }
    const forwardButton = event.target.closest('[data-forward-message]');
    if (forwardButton) {
      const message = activeDetail?.messages?.find(item => Number(item.id) === Number(forwardButton.dataset.forwardMessage));
      if (message && !message.is_deleted && canSendMessages) openCompose('forward', message);
      return;
    }
    const jumpButton = event.target.closest('[data-jump-message]');
    if (jumpButton) {
      jumpToMessage(jumpButton.dataset.jumpMessage);
      return;
    }
    const replyButton = event.target.closest('[data-reply-message]');
    if (replyButton) {
      beginReply(replyButton.dataset.replyMessage);
      return;
    }
    const editButton = event.target.closest('[data-edit-message]');
    if (editButton) {
      beginEdit(editButton.dataset.editMessage);
      return;
    }
    const likeButton = event.target.closest('[data-like-message]');
    if (likeButton && activeConversationId && canSendMessages) {
      likeButton.disabled = true;
      try {
        const response = await hub.api(`/api/messages/${activeConversationId}/messages/${likeButton.dataset.likeMessage}/like`, {
          method: 'POST', body: { liked: likeButton.getAttribute('aria-pressed') !== 'true' },
        });
        renderThread(response.data);
      } catch (error) {
        hub.toast('Like not updated', error.message, 'error', 5000);
      } finally {
        likeButton.disabled = false;
      }
      return;
    }
    const reportButton = event.target.closest('[data-report-message]');
    if (reportButton) {
      openMessageReport(reportButton.dataset.reportMessage);
      return;
    }
    const button = event.target.closest('[data-delete-message]');
    if (!button || !activeConversationId || !canDeleteMessages) return;
    const accepted = await hub.confirm({
      title: 'Delete this message?',
      message: 'The message will be removed for everyone in this conversation. Copies already forwarded to other conversations are not removed. A deleted-message marker remains.',
      confirmLabel: 'Delete message',
      danger: true,
    });
    if (!accepted) return;
    button.disabled = true;
    try {
      const response = await hub.api(`/api/messages/${activeConversationId}/messages/${button.dataset.deleteMessage}/delete`, { method: 'POST', body: {} });
      renderThread(response.data);
      await refreshInbox();
      hub.toast('Message deleted', 'It has been removed for everyone in this conversation.');
    } catch (error) {
      button.disabled = false;
      hub.toast('Message not deleted', error.message, 'error', 5000);
    }
  });

  messageInput?.addEventListener('input', (event) => {
    resizeComposer();
    updateComposerState();
    if (event.isTrusted) updateLocalTyping();
  });
  messageInput?.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && editingMessage) {
      event.preventDefault();
      finishEditing({ restoreDraft: true, focus: true });
      return;
    }
    if (event.key === 'Escape' && replyingTo) {
      event.preventDefault();
      clearReply({ focus: true });
      return;
    }
    if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
      event.preventDefault();
      composer?.requestSubmit();
    }
  });
  replyCancel?.addEventListener('click', () => clearReply({ focus: true }));
  editCancel?.addEventListener('click', () => finishEditing({ restoreDraft: true, focus: true }));
  messageImageInput?.addEventListener('change', () => selectImages('thread', messageImageInput.files || []));
  messageInput?.addEventListener('paste', (event) => { if (canSendMessages && !editingMessage) pastedAttachment(event, 'thread'); });

  // Reuse the same accessible compact recipient control for group members and forwarding.
  function selectableMessage(message) {
    return !message.is_system && !message.is_deleted && ((canDeleteMessages && message.is_mine) || (canSendMessages && (!message.has_image || message.image_available)));
  }

  function messageSelectionEntries() {
    return [...messageSelection].map(([id, token]) => ({ id, token }));
  }

  function syncMessageSelection(animate = false) {
    if (!messageSelectionPanel) return;
    const messages = (activeDetail?.messages || []).filter(selectableMessage);
    const byId = new Map(messages.map(message => [Number(message.id), message]));
    for (const id of messageSelection.keys()) if (!byId.has(id)) messageSelection.delete(id);
    const chosen = [...messageSelection.keys()].map(id => byId.get(id));
    const stale = chosen.some(message => messageSelection.get(Number(message.id)) !== message.selection_token);
    const onlyMine = chosen.every(message => message.is_mine);
    const forwardable = chosen.every(message => !message.has_image || message.image_available);
    const busy = messageSelectionBusy || sending || composeSending;
    threadMessages?.querySelectorAll('[data-message-id]').forEach(row => {
      const message = byId.get(Number(row.dataset.messageId));
      const control = row.querySelector('.message-select-control');
      const checkbox = control?.querySelector('input');
      if (!control || !checkbox) return;
      const reveal = messageSelectionActive && Boolean(message);
      const wasHidden = control.hidden;
      control.hidden = !reveal;
      checkbox.checked = messageSelection.has(Number(row.dataset.messageId));
      checkbox.disabled = !reveal || busy;
      row.classList.toggle('is-message-selected', checkbox.checked);
      row.classList.toggle('is-message-selection-stale', checkbox.checked && message && messageSelection.get(Number(message.id)) !== message.selection_token);
      if (reveal && wasHidden && animate && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) control.animate([
        { opacity: 0, transform: 'translateX(-6px) scale(.85)' }, { opacity: 1, transform: 'none' },
      ], { duration: 180, easing: 'ease-out' });
    });
    const all = messageSelectionPanel.querySelector('[data-message-selection-all]');
    all.checked = messages.length > 0 && chosen.length === messages.length;
    all.indeterminate = chosen.length > 0 && chosen.length < messages.length;
    all.disabled = busy || !messages.length;
    messageSelectionPanel.querySelector('[data-message-selection-count]').textContent = `${chosen.length} selected${stale ? ' · changed — reselect' : ''}`;
    const hint = messageSelectionPanel.querySelector('[data-message-selection-hint]');
    hint.textContent = stale ? 'A selected message changed. Untick and reselect it before continuing.'
      : (!canDeleteMessages ? 'Select messages to forward. Message deletion is not available.'
      : (!onlyMine ? 'Delete is only available for your own messages. Use My messages to select yours.'
        : (!forwardable ? 'Expired attachments cannot be forwarded. You can still delete your own messages.' : 'Selection applies to messages currently loaded in this chat.')));
    messageSelectionPanel.querySelectorAll('button').forEach(button => { button.disabled = busy || !chosen.length; });
    const mine = messageSelectionPanel.querySelector('[data-message-selection-mine]');
    if (mine) mine.disabled = busy || !messages.some(message => message.is_mine);
    const forward = messageSelectionPanel.querySelector('[data-message-selection-forward]');
    if (forward) forward.disabled = busy || !chosen.length || stale || !forwardable;
    const remove = messageSelectionPanel.querySelector('[data-message-selection-delete]');
    if (remove) {
      remove.hidden = !canDeleteMessages;
      remove.disabled = !canDeleteMessages || busy || !chosen.length || stale || !onlyMine;
    }
    messageSelectionToggle.hidden = !canSendMessages && !canDeleteMessages;
    messageSelectionToggle.disabled = busy || !messages.length;
    if (list) list.inert = messageSelectionBusy;
  }

  function setMessageSelection(active, animate = true) {
    if (!messageSelectionPanel) return;
    const change = () => {
      messageSelectionActive = Boolean(active);
      if (!active) messageSelection.clear();
      if (!active && messageSelectionPanel.contains(document.activeElement)) messageSelectionToggle.focus({ preventScroll: true });
      messageSelectionPanel.hidden = !active;
      messageSelectionToggle.setAttribute('aria-expanded', String(Boolean(active)));
      messageSelectionToggle.querySelector('span').textContent = active ? 'Done' : 'Select';
      thread.classList.toggle('message-selection-mode', Boolean(active));
      syncMessageSelection(animate);
    };
    if (messageSelectionSize) messageSelectionSize.change(change, { animate }); else change();
  }

  function toggleMessageSelection(message) {
    if (messageSelection.has(Number(message.id))) messageSelection.delete(Number(message.id));
    else messageSelection.set(Number(message.id), message.selection_token);
    syncMessageSelection();
  }

  messageSelectionToggle?.addEventListener('click', () => { if (!messageSelectionBusy) setMessageSelection(!messageSelectionActive); });
  messageSelectionPanel?.querySelector('[data-message-selection-clear]')?.addEventListener('click', () => { messageSelection.clear(); syncMessageSelection(); });
  messageSelectionPanel?.querySelector('[data-message-selection-all]')?.addEventListener('change', event => {
    messageSelection.clear();
    if (event.target.checked) (activeDetail?.messages || []).filter(selectableMessage).forEach(message => messageSelection.set(Number(message.id), message.selection_token));
    syncMessageSelection();
  });
  messageSelectionPanel?.querySelector('[data-message-selection-mine]')?.addEventListener('click', () => {
    messageSelection.clear();
    (activeDetail?.messages || []).filter(message => message.is_mine && selectableMessage(message)).forEach(message => messageSelection.set(Number(message.id), message.selection_token));
    syncMessageSelection();
  });
  threadMessages?.addEventListener('change', event => {
    if (!event.target.matches('[data-message-select]') || !messageSelectionActive || messageSelectionBusy) return;
    const message = activeDetail?.messages?.find(item => Number(item.id) === Number(event.target.value));
    if (message && selectableMessage(message)) toggleMessageSelection(message);
  });
  thread?.addEventListener('keydown', event => {
    if (event.key === 'Escape' && messageSelectionActive && !messageSelectionBusy && !document.querySelector('dialog[open]')) {
      event.preventDefault(); setMessageSelection(false);
    }
  });
  messageSelectionPanel?.querySelector('[data-message-selection-forward]')?.addEventListener('click', () => {
    const selected = (activeDetail?.messages || []).filter(message => messageSelection.has(Number(message.id)));
    if (selected.length && !messageSelectionBusy) openCompose('forward', selected[0], messageSelectionEntries());
  });
  messageSelectionPanel?.querySelector('[data-message-selection-delete]')?.addEventListener('click', async () => {
    if (messageSelectionBusy || !messageSelection.size || !canDeleteMessages) return;
    const id = activeConversationId;
    const entries = messageSelectionEntries();
    messageSelectionBusy = true;
    syncMessageSelection();
    try {
      if (!await hub.confirm({ title: `Delete ${entries.length} selected message${entries.length === 1 ? '' : 's'}?`,
        message: 'Your selected messages and attachments will be removed for everyone in this conversation. Already-forwarded copies are not removed. Deleted-message markers remain.',
        confirmLabel: 'Delete selected', danger: true })) return;
      const response = await hub.api(`/api/messages/${id}/selection/delete`, { method: 'POST', body: { messages: entries } });
      if (activeConversationId === id) { setMessageSelection(false); renderThread(response.data); }
      await refreshInbox();
      hub.toast('Messages deleted', `${response.deleted_count || entries.length} selected messages removed from this conversation.`);
    } catch (error) {
      hub.toast('Messages not deleted', error.message, 'error', 5000);
    } finally { messageSelectionBusy = false; syncMessageSelection(); }
  });

  function memberChoice(person, checked, name, detail) {
    const label = element('label');
    label.dataset.search = [person.display_name, person.username, detail].join(' ').toLowerCase();
    const input = element('input');
    input.type = 'checkbox'; input.name = name; input.value = String(person.id); input.checked = checked;
    const check = element('span', 'message-radio-check', '✓');
    const avatar = hub.applyAvatar(element('span', 'person-avatar', initials(person)), person);
    const copy = element('span');
    copy.append(element('strong', '', person.display_name || person.username || 'Former user'), element('small', '', detail || person.position || 'ERC Hub'));
    label.append(input, check, avatar, copy);
    return label;
  }

  function groupAvatar(node) {
    node.innerHTML = '<svg class="message-group-avatar" aria-hidden="true" viewBox="0 0 24 24"><circle cx="9" cy="8" r="3"/><path d="M3 20v-2a6 6 0 0 1 12 0v2M16 5a3 3 0 0 1 0 6m2 3a5 5 0 0 1 3 4v2"/></svg>';
  }

  function syncGroupOwnerChoices() {
    if (!managingGroupAsAdmin || !groupOwner) return;
    const selected = groupOwner.value;
    const members = new Set([...groupMembers.querySelectorAll('input:checked')].map(input => Number(input.value)));
    const choices = adminGroupsState.accounts.filter(person => members.has(Number(person.id)) && (person.can_own || Number(person.id) === Number(managedGroupRecord.created_by_user_id)));
    const placeholder = element('option', '', 'Choose a Selected Member'); placeholder.value = '';
    groupOwner.replaceChildren(placeholder, ...choices.map(person => {
      const option = element('option', '', person.display_name || person.username); option.value = String(person.id); return option;
    }));
    groupOwner.value = selected;
  }

  function syncAdminGroupControls() {
    if (!managingGroupAsAdmin) return;
    const closed = managedGroupRecord?.is_closed;
    groupDialog.querySelectorAll('button, input, select, summary').forEach(control => {
      if (control.matches('button, input, select')) control.disabled = groupSaving;
      if (control.matches('summary')) control.setAttribute('aria-disabled', String(groupSaving));
    });
    groupMembers.querySelectorAll('input').forEach(input => { input.disabled = groupSaving || closed; });
    groupName.readOnly = groupSaving || closed;
    groupOwner.disabled = groupSaving || closed;
    groupDeleteButton.disabled = groupSaving || groupDeleteName.value !== managedGroupRecord.group_name;
  }

  function openGroupEditor(conversation, moderating = false) {
    if (!conversation?.is_group || !groupDialog || groupSaving) return;
    if (moderating && !isMessageAdmin) return;
    managingGroupAsAdmin = moderating;
    managedGroupRecord = moderating ? structuredClone(conversation) : null;
    managingGroupId = Number(conversation.id);
    const owner = (moderating || (Number(conversation.created_by_user_id) === currentUserId && canStartMessages && canSendMessages)) && !conversation.is_closed;
    groupDialog.classList.toggle('message-admin-dialog', moderating);
    groupDialog.querySelector('h2').textContent = moderating ? 'Manage Group' : 'Group Details';
    groupDialog.querySelector('[data-group-admin-fields]')?.toggleAttribute('hidden', !moderating);
    groupDialog.querySelector('[data-group-reopen]')?.toggleAttribute('hidden', !moderating || !conversation.is_closed);
    groupDialog.querySelector('[data-group-leave]').hidden = moderating;
    groupDialog.querySelector('[data-group-leave-help]').hidden = moderating;
    if (groupDeleteSection) {
      groupDeleteSection.hidden = !moderating;
      if (groupDeleteDisclosure) groupDeleteDisclosure.setOpen(false, { animate: false }); else groupDeleteSection.open = false;
      groupDeleteName.value = ''; groupDeleteButton.disabled = true;
    }
    groupName.value = conversation.group_name;
    groupName.readOnly = !owner;
    groupDialog.querySelector('[data-group-save]').hidden = !owner;
    groupDialog.querySelector('[data-group-end]').hidden = !owner;
    groupDialog.querySelector('[data-group-help]').textContent = moderating
      ? conversation.is_closed ? 'Closed — members keep the history. Reopen to allow messages and change group details.' : 'Change the name, members or owner. This does not add you to the group or grant access to private messages.'
      : conversation.is_closed ? 'This group is closed. Its messages and group activity remain available to existing members.' : owner
      ? 'You own this group. Select members below; untick a member to remove their access.'
      : 'Only the group owner can change its name or membership.';
    const members = new Map((conversation.members || []).map(member => [Number(member.id), member]));
    const choices = new Map(members);
    if (owner) (moderating ? adminGroupsState.accounts.filter(person => person.can_receive) : state.users || []).forEach(person => { if (!choices.has(Number(person.id))) choices.set(Number(person.id), person); });
    groupMembers.replaceChildren(element('legend', 'sr-only', 'Group members'));
    choices.forEach(person => {
      const self = Number(person.id) === currentUserId;
      const isOwner = Number(person.id) === Number(conversation.created_by_user_id);
      const label = memberChoice(person, members.has(Number(person.id)), 'member_user_ids[]',
        isOwner ? 'Group owner' : (members.has(Number(person.id)) ? 'Member' : 'Add to group'));
      label.querySelector('input').disabled = !owner || (!moderating && self);
      groupMembers.append(label);
    });
    groupSearch.value = '';
    if (moderating) {
      syncGroupOwnerChoices(); groupOwner.value = String(conversation.created_by_user_id || '');
      syncAdminGroupControls();
    }
    hub.showDialog(groupDialog);
  }
  root.querySelector('[data-thread-group]')?.addEventListener('click', () => openGroupEditor(activeDetail?.conversation));
  groupSearch?.addEventListener('input', () => {
    const query = groupSearch.value.trim().toLowerCase();
    groupMembers.querySelectorAll('label').forEach(label => { label.hidden = query && !label.dataset.search.includes(query); });
  });
  groupMembers?.addEventListener('change', event => {
    syncGroupOwnerChoices();
    if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches) event.target.closest('label')?.querySelector('.message-radio-check')?.animate([
      { transform: 'scale(.85)' }, { transform: 'scale(1)' },
    ], { duration: 180, easing: 'ease-out' });
  });
  groupDialog?.querySelectorAll('[data-group-close]').forEach(button => button.addEventListener('click', () => { if (!groupSaving) hub.closeDialog(groupDialog); }));
  groupDialog?.addEventListener('cancel', event => { if (groupSaving) event.preventDefault(); });

  async function saveAdminGroup(action = 'update') {
    if (!managingGroupAsAdmin || groupSaving || !managedGroupRecord) return;
    const group = managedGroupRecord;
    if (action === 'delete' && groupDeleteName.value !== group.group_name) return;
    const payload = { action, management_token: group.management_token };
    if (action === 'update') Object.assign(payload, { name: groupName.value.trim(), owner_user_id: Number(groupOwner.value), member_user_ids: [...groupMembers.querySelectorAll('input:checked')].map(input => Number(input.value)) });
    if (action === 'delete') payload.confirm_name = groupDeleteName.value;
    groupSaving = true; groupDialog.setAttribute('aria-busy', 'true'); syncAdminGroupControls();
    try {
      const result = await hub.api(`/api/messages/admin/groups/${group.id}`, { method: 'POST', body: payload });
      hub.closeDialog(groupDialog);
      await loadAdminGroups();
      await refreshInbox();
      if (Number(group.id) === activeConversationId) await refreshThread();
      const labels = { update: ['Group Updated', 'The name, members and owner have been saved.'], close: ['Group Closed', 'Messages are paused. Everyone keeps the history.'], reopen: ['Group Reopened', 'Current members can send messages again.'], delete: ['Group Permanently Deleted', 'The group and its messages have been removed for everyone.'] };
      hub.toast(...labels[action]);
      if (result.attachment_cleanup_pending) hub.toast('Attachment Cleanup Needed', 'The group is deleted, but some files need server cleanup. Please contact the Site Administrator.', 'error', 8000);
    } catch (error) {
      hub.toast('Group Not Changed', error.message, 'error', 7000);
    } finally { groupSaving = false; groupDialog.setAttribute('aria-busy', 'false'); syncAdminGroupControls(); }
  }
  groupDeleteName?.addEventListener('input', syncAdminGroupControls);
  groupDialog?.querySelector('[data-group-reload]')?.addEventListener('click', async () => {
    if (groupSaving || !await hub.confirm({ title: 'Reload Group Details?', message: 'Any unsaved group changes will be replaced with the latest saved details.', confirmLabel: 'Reload Details' })) return;
    const id = managingGroupId;
    if (await loadAdminGroups()) {
      const latest = adminGroupsState.groups.find(group => Number(group.id) === id);
      if (latest) openGroupEditor(latest, true);
      else { hub.closeDialog(groupDialog); hub.toast('Group No Longer Available', 'This group has been permanently deleted.'); }
    }
  });
  groupDialog?.querySelector('[data-group-reopen]')?.addEventListener('click', async () => {
    if (!groupSaving && await hub.confirm({ title: 'Reopen This Group?', message: 'Current members will be able to send messages again. The existing history is kept.', confirmLabel: 'Reopen Group' })) saveAdminGroup('reopen');
  });
  groupDeleteButton?.addEventListener('click', async () => {
    if (!groupSaving && groupDeleteName.value === managedGroupRecord?.group_name && await hub.confirm({ title: 'Permanently Delete This Group?', message: `“${managedGroupRecord.group_name}” and all its messages and attachments will be permanently removed for everyone. This cannot be undone.`, confirmLabel: 'Permanently Delete', danger: true })) saveAdminGroup('delete');
  });

  async function saveGroup(leaving = false, closing = false) {
    if (managingGroupAsAdmin) return saveAdminGroup(closing ? 'close' : 'update');
    if (groupSaving || !managingGroupId) return;
    const id = managingGroupId;
    groupSaving = true;
    groupDialog.setAttribute('aria-busy', 'true');
    groupDialog.querySelectorAll('button').forEach(button => { button.disabled = true; });
    groupName.readOnly = true;
    try {
      const ids = [...groupMembers.querySelectorAll('input:checked')].map(input => Number(input.value)).filter(value => value !== currentUserId);
      const result = await hub.api(`/api/messages/${id}/group`, { method: 'POST', body: closing ? { action: 'close' } : leaving ? { action: 'leave' } : { name: groupName.value.trim(), member_user_ids: ids } });
      hub.closeDialog(groupDialog);
      if (leaving && activeConversationId === id) {
        stopLocalTyping(); stopViewing(); forgetConversation(id);
        activeConversationId = 0; activeDetail = null;
        if (editingMessage) finishEditing({ restoreDraft: false });
        clearReply(); clearImageDraft('thread');
        if (messageInput) messageInput.value = '';
        window.history.replaceState({}, '', hub.url('/messages'));
        showThreadState('✉', 'You left the group', 'You no longer receive messages or have access to this group.', canStartMessages);
        root.classList.remove('thread-open');
      } else if (activeConversationId === id) renderThread(result.data);
      await refreshInbox().catch(() => {});
      hub.toast(closing ? 'Group closed' : leaving ? 'Group left' : 'Group saved', closing ? 'Everyone keeps the history. No new messages can be sent.' : leaving ? 'Other members keep their conversation.' : 'The group name and membership have been updated.');
    } catch (error) {
      hub.toast('Group not changed', error.message, 'error', 5000);
    } finally {
      groupSaving = false;
      groupDialog.setAttribute('aria-busy', 'false');
      groupDialog.querySelectorAll('button').forEach(button => { button.disabled = false; });
      groupName.readOnly = !(Number(activeDetail?.conversation?.created_by_user_id) === currentUserId && canStartMessages && canSendMessages && !activeDetail?.conversation?.is_closed);
    }
  }
  groupDialog?.querySelector('[data-group-form]')?.addEventListener('submit', event => { event.preventDefault(); saveGroup(); });
  groupDialog?.querySelector('[data-group-leave]')?.addEventListener('click', async () => {
    if (!groupSaving && await hub.confirm({ title: 'Leave this group?', message: 'You will lose access to this group and its attachments, and stop receiving new messages. Other members keep their messages.', confirmLabel: 'Leave group', danger: true })) saveGroup(true);
  });
  groupDialog?.querySelector('[data-group-end]')?.addEventListener('click', async () => {
    if (!groupSaving && await hub.confirm({ title: 'Close this group for everyone?',
      message: 'No one will be able to send new messages or change the group. Current members keep the history, including a notice that you closed it. Only an Administrator can reopen it.',
      confirmLabel: 'Close group for everyone', danger: true })) saveGroup(false, true);
  });

  function filterRecipients() {
    const query = (recipientSearch?.value || '').trim().toLowerCase();
    let visible = 0;
    recipientOptions.forEach((option) => {
      const source = forwardingMessage && (state.conversations || []).find(item => Number(item.id) === forwardingSourceId);
      const sameDirect = source && !source.is_group && Number(option.querySelector('input')?.value) === Number(source.other_user_id);
      const matches = !sameDirect && (!query || (option.dataset.search || '').includes(query));
      option.hidden = !matches;
      if (matches) visible += 1;
    });
    if (recipientEmpty) recipientEmpty.hidden = recipientOptions.length !== 0;
    if (recipientFilterEmpty) recipientFilterEmpty.hidden = visible !== 0 || recipientOptions.length === 0;
  }

  function selectedComposeRecipients() {
    return [...(composeForm?.querySelectorAll('input[name="recipient_user_ids[]"]:checked') || [])];
  }

  function updateComposeState() {
    const chosen = selectedComposeRecipients();
    const isForward = Boolean(forwardingMessage);
    const isGroup = !isForward && composeMode?.value === 'group';
    const requesting = isGroup && !isMessageAdmin;
    const targetCount = composeForm?.querySelectorAll('[name="conversation_ids[]"]:checked').length || 0;
    const total = chosen.length + targetCount;
    const names = chosen.map((input) => input.closest('label')?.querySelector('strong')?.textContent || '');
    const messageLength = composeMessage?.value.length || 0;
    if (composeCount) composeCount.textContent = String(messageLength);
    if (recipientTotal) recipientTotal.textContent = `${total} selected${total > 45 ? ' · maximum 45' : ''}`;
    if (recipientClear) {
      recipientClear.hidden = total === 0;
      recipientClear.disabled = composeSending;
    }
    if (composeSelection) {
      composeSelection.textContent = isForward ? `${total} destination${total === 1 ? '' : 's'} selected` : (chosen.length > 1 ? `To: ${chosen.length} people` : (names[0] ? `To: ${names[0]}` : 'Choose recipients'));
      composeSelection.title = names.join(', ');
    }
    if (composeSubmit) {
      composeSubmit.disabled = composeSending || total === 0 || total > 45 || (isGroup && (chosen.length < 2 || !composeGroupName?.value.trim()))
        || (isGroup && !isMessageAdmin && !groupsOnApproval)
        || (!isForward && !requesting && !composeMessage?.value.trim() && !imageDrafts.compose.files.length);
      composeSubmit.textContent = composeSending ? (requesting ? 'Requesting…' : 'Sending…') : (isForward ? 'Forward Message' : (isGroup ? (requesting ? 'Request Group' : 'Create Group') : (chosen.length > 1 ? `Send to ${chosen.length}` : 'Send Message')));
    }
    if (composeForm) composeForm.setAttribute('aria-busy', String(composeSending));
    if (composeMessage) composeMessage.readOnly = composeSending;
    if (composeMode) composeMode.disabled = composeSending;
    if (composeGroupName) composeGroupName.readOnly = composeSending;
    syncAttachmentDraftControls('compose');
    const recipientList = composeDialog?.querySelector('[data-recipient-list]');
    if (recipientList) recipientList.disabled = composeSending;
    const targets = composeDialog?.querySelector('[data-forward-targets]');
    if (targets) targets.disabled = composeSending;
    composeDialog?.querySelectorAll('[data-dialog-close], [data-compose-image-remove]').forEach((button) => { button.disabled = composeSending; });
  }

  function syncComposeMode(animate = false) {
    if (composeMode?.value === 'group' && !isMessageAdmin && !groupsOnApproval) composeMode.value = 'separate';
    const isForward = Boolean(forwardingMessage);
    const isGroup = !isForward && composeMode?.value === 'group';
    const requesting = isGroup && !isMessageAdmin;
    ['message-field', 'attachments', 'information'].forEach(key => {
      const field = composeDialog?.querySelector(`[data-compose-${key}]`);
      if (field) field.hidden = isForward || requesting;
    });
    const groupField = composeDialog?.querySelector('[data-compose-group-field]');
    if (groupField) {
      const appearing = groupField.hidden && isGroup;
      groupField.hidden = !isGroup;
      if (appearing && animate && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) groupField.animate([
        { opacity: 0, transform: 'translateY(-6px)' }, { opacity: 1, transform: 'none' },
      ], { duration: 200, easing: 'ease-out' });
    }
    if (composeGroupName) composeGroupName.required = isGroup;
    const description = composeDialog?.querySelector('[data-compose-description]');
    if (description) description.textContent = isForward ? (canStartMessages ? 'Choose people or groups. A separate copy will be sent to each destination.' : 'Choose existing conversations. A separate copy will be sent to each destination.')
      : (requesting ? 'Choose a group name and at least two other members. An Administrator must approve it before the group is created. Messaging starts after approval.'
        : isGroup ? 'Choose at least two people and name your group. Everyone in the group can see its members, messages and replies.'
        : 'Choose one or more people. Each receives a separate private message; replies and other recipients stay private.');
    const title = composeDialog?.querySelector('#compose-dialog-title');
    if (title) title.textContent = isForward ? (forwardingSelection?.length > 1 ? `Forward ${forwardingSelection.length} Messages` : 'Forward Message') : (requesting ? 'Request Group' : (isGroup ? 'New Group Chat' : 'New Message'));
    updateComposeState();
  }

  function openCompose(mode = 'separate', message = null, selection = null) {
    if (composeSending || !canSendMessages || (mode !== 'forward' && !canStartMessages) || !composeDialog || !composeForm) return;
    if (mode === 'group' && !isMessageAdmin && !groupsOnApproval) return;
    composeForm.reset();
    forwardingMessage = mode === 'forward' ? message : null;
    forwardingSelection = forwardingMessage ? selection : null;
    forwardingSourceId = forwardingMessage ? activeConversationId : 0;
    if (composeMode) composeMode.value = mode === 'group' ? 'group' : 'separate';
    const isForward = Boolean(forwardingMessage);
    ['mode-field', 'message-field', 'attachments', 'information'].forEach(key => {
      const field = composeDialog.querySelector(`[data-compose-${key}]`);
      if (field) field.hidden = isForward;
    });
    composeDialog.querySelector('[data-compose-people]').hidden = isForward && !canStartMessages;
    const preview = composeDialog.querySelector('[data-forward-preview]');
    preview.hidden = !isForward;
    const selectedMessages = forwardingSelection ? (activeDetail?.messages || []).filter(item => forwardingSelection.some(entry => entry.id === Number(item.id))) : [];
    preview.querySelector('strong').textContent = selectedMessages.length > 1 ? `${selectedMessages.length} selected messages` : 'Forwarded message';
    preview.querySelector('[data-forward-excerpt]').textContent = selectedMessages.length > 1
      ? selectedMessages.slice(0, 6).map((item, index) => `${index + 1}. ${messageExcerpt(attachmentDescription(item), 120)}`).join('\n') + (selectedMessages.length > 6 ? `\n+ ${selectedMessages.length - 6} more` : '')
      : (isForward ? (message.body || attachmentDescription(message)) : '');
    const targets = composeDialog.querySelector('[data-forward-targets]');
    targets.hidden = !isForward;
    targets.querySelector('legend').textContent = canStartMessages ? 'Groups' : 'Existing conversations';
    const choices = composeDialog.querySelector('[data-forward-conversations]');
    choices.replaceChildren();
    if (isForward) (state.conversations || []).filter(item => !item.is_closed && Number(item.id) !== forwardingSourceId && (!canStartMessages || item.is_group)
      && item.other_active && !item.blocked_by_me && !item.blocked_for_me).forEach(item => {
      choices.append(memberChoice({ id: item.id, display_name: item.other_name, initials: item.is_group ? 'GR' : item.other_initials }, false,
        'conversation_ids[]', item.is_group ? `${item.member_count} members · group` : 'Existing private chat'));
    });
    if (isForward && !choices.childElementCount) {
      if (canStartMessages) targets.hidden = true;
      else choices.append(element('p', 'message-group-help', 'No other available conversations yet.'));
    }
    clearImageDraft('compose');
    if (recipientSearch) recipientSearch.value = '';
    filterRecipients();
    syncComposeMode();
    hub.showDialog(composeDialog);
    window.setTimeout(() => recipientSearch?.focus(), 40);
  }

  root.querySelectorAll('[data-new-message], [data-empty-compose], [data-thread-compose]').forEach((button) => button.addEventListener('click', openCompose));
  root.querySelector('[data-new-group]')?.addEventListener('click', () => openCompose('group'));
  composeMode?.addEventListener('change', () => syncComposeMode(true));
  composeGroupName?.addEventListener('input', updateComposeState);
  composeDialog?.querySelector('[data-forward-conversations]')?.addEventListener('change', updateComposeState);
  root.querySelector('[data-thread-back]')?.addEventListener('click', () => {
    stopLocalTyping();
    stopViewing();
    root.classList.remove('thread-open');
  });
  search?.addEventListener('input', renderInbox);
  recipientSearch?.addEventListener('input', filterRecipients);
  recipientOptions.forEach((option) => option.querySelector('input')?.addEventListener('change', () => {
    updateComposeState();
    if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
      option.querySelector('.message-radio-check')?.animate([{ transform: 'scale(.88)' }, { transform: 'scale(1)' }], { duration: 160, easing: 'ease-out' });
    }
  }));
  recipientClear?.addEventListener('click', () => {
    composeForm.querySelectorAll('input[type="checkbox"]:checked').forEach(input => { input.checked = false; });
    updateComposeState();
  });
  composeMessage?.addEventListener('input', updateComposeState);
  composeImageInput?.addEventListener('change', () => selectImages('compose', composeImageInput.files || []));
  composeMessage?.addEventListener('paste', (event) => pastedAttachment(event, 'compose'));
  composeDialog?.querySelectorAll('[data-dialog-close]').forEach((button) => button.addEventListener('click', () => {
    clearImageDraft('compose');
    hub.closeDialog(composeDialog);
  }));
  composeDialog?.addEventListener('close', () => clearImageDraft('compose'));
  composeDialog?.addEventListener('cancel', (event) => { if (composeSending) event.preventDefault(); });

  composeForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (composeSending || (!forwardingMessage && !canStartMessages) || !canSendMessages || composeSubmit?.disabled) return;
    const recipientIds = selectedComposeRecipients().map((input) => Number(input.value));
    const message = composeMessage?.value.trim() || '';
    const targetIds = [...composeForm.querySelectorAll('[name="conversation_ids[]"]:checked')].map(input => Number(input.value));
    const isGroup = !forwardingMessage && composeMode?.value === 'group';
    const requesting = isGroup && !isMessageAdmin;
    if ((requesting && !groupsOnApproval) || recipientIds.length + targetIds.length === 0 || recipientIds.length + targetIds.length > 45 || (!forwardingMessage && !requesting && !message && !imageDrafts.compose.files.length)) return;
    composeSending = true;
    updateComposeState();
    try {
      if (forwardingMessage) {
        messageSelectionBusy = Boolean(forwardingSelection);
        syncMessageSelection();
        const sourceId = forwardingSourceId;
        const count = forwardingSelection?.length || 1;
        await hub.api(forwardingSelection ? `/api/messages/${sourceId}/selection/forward` : `/api/messages/${sourceId}/messages/${forwardingMessage.id}/forward`, {
          method: 'POST', body: { recipient_user_ids: recipientIds, conversation_ids: targetIds, ...(forwardingSelection ? { messages: forwardingSelection } : {}) },
        });
        hub.closeDialog(composeDialog);
        if (forwardingSelection && activeConversationId === sourceId) setMessageSelection(false);
        forwardingMessage = null;
        forwardingSelection = null;
        await refreshInbox().catch(() => {});
        await refreshThread().catch(() => {});
        hub.toast(count > 1 ? 'Messages forwarded' : 'Message forwarded', `${count > 1 ? `${count} messages were copied in their original order. ` : 'A separate copy was sent. '}The original conversation stays private.`);
        return;
      }
      const requestBody = new FormData();
      requestBody.set('MAX_FILE_SIZE', String(maximumImageBytes));
      recipientIds.forEach((id) => requestBody.append('recipient_user_ids[]', String(id)));
      requestBody.set('message', requesting ? '' : message);
      requestBody.set('mode', isGroup ? 'group' : 'separate');
      if (isGroup) requestBody.set('group_name', composeGroupName.value.trim());
      if (!requesting) appendDraftAttachments(requestBody, imageDrafts.compose.files.map((entry) => entry.file));
      const response = await hub.api('/api/messages', {
        method: 'POST',
        body: requestBody,
      });
      if (response.approval_pending) {
        clearImageDraft('compose');
        hub.closeDialog(composeDialog);
        await refreshInbox();
        hub.toast('Group Requested', 'An Administrator has been notified. The group will be available once approved.');
        return;
      }
      activeConversationId = Number(response.conversation_id);
      activeDetail = response.data;
      clearImageDraft('compose');
      hub.closeDialog(composeDialog);
      await refreshInbox().catch(() => hub.toast('Message Sent', 'Your inbox could not refresh. Reload the page to see all conversations.', 'warning'));
      renderThread(response.data, { forceBottom: true });
      startViewing(activeConversationId);
      root.classList.add('thread-open');
      window.history.replaceState({}, '', hub.url(`/messages?conversation=${activeConversationId}`));
      rememberConversation(activeConversationId);
      hub.toast(isGroup ? 'Group Created' : 'Message Sent', isGroup ? 'All group members share this conversation.' : (recipientIds.length > 1 ? `Sent separately to ${recipientIds.length} people. Replies remain private.` : 'Your private conversation is ready.'));
      messageInput?.focus();
    } catch (error) {
      hub.toast(forwardingMessage ? 'Messages Not Forwarded' : requesting ? 'Group Not Requested' : 'Message Not Sent', error.message, 'error', 5000);
    } finally {
      composeSending = false;
      messageSelectionBusy = false;
      updateComposeState();
      syncMessageSelection();
    }
  });

  cacheInboxPresence();
  renderInbox();
  refreshOnlineStatus();
  const onlinePollTimer = window.setInterval(refreshOnlineStatus, 5000);
  const onlineExpiryTimer = window.setInterval(() => { if (!document.hidden) syncOnlineIndicators(); }, 1000);
  updateReportCount(state.open_report_count);
  syncGroupCreationPolicy();
  renderGroupRequests();
  if (activeConversationId > 0) openConversation(activeConversationId, { forceBottom: true });
  else showThreadState('✉', 'Your private inbox', canStartMessages ? 'Select a conversation or write a new message.' : 'Select a conversation to read its messages.', canStartMessages);
  if (autoOpenReports) openMessageAdmin('reports');
  else if (autoOpenGroups) openMessageAdmin('groups');
  else if (autoOpenGroupRequests) {
    if (isMessageAdmin) openMessageAdmin('group-requests');
    else if (groupRequestsDialog) hub.showDialog(groupRequestsDialog);
  }

  root.addEventListener('erc:live-update', () => {
    refreshLiveMessages();
    refreshOnlineStatus();
  });
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'hidden') {
      stopLocalTyping();
      stopViewing();
      return;
    }
    if (activeConversationId && activeDetail && root.classList.contains('thread-open')) {
      startViewing(activeConversationId);
    }
    refreshOnlineStatus();
    if (liveRefreshQueued) refreshLiveMessages();
  });
  window.addEventListener('beforeunload', () => {
    window.clearInterval(onlinePollTimer);
    window.clearInterval(onlineExpiryTimer);
    stopLocalTyping();
    stopViewing();
    clearImageDraft('thread');
    clearImageDraft('compose');
  });
})();

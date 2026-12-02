(() => {
  'use strict';
  const root = document.querySelector('[data-admin-root]');
  const hub = window.ERCHub;
  if (!root || !hub) return;
  const template = root.querySelector('[data-admin-state]');
  let state;
  try { state = JSON.parse(template.content.textContent); } catch { return; }
  const testData = state.tests;
  const leaveData = state.leave;
  const peopleData = state.people || [];
  const permissionData = state.permissions;
  const byId = (items, id) => items.find((item) => Number(item.id) === Number(id));
  const lines = (value) => String(value || '').split(/\r?\n/).map((item) => item.trim()).filter(Boolean);
  const setBusy = (button, busy, label = 'Saving…') => {
    if (!button) return;
    if (busy) { button.dataset.oldLabel = button.textContent; button.disabled = true; button.textContent = label; }
    else { button.disabled = false; button.textContent = button.dataset.oldLabel || button.textContent; }
  };
  const successReload = (title, message) => {
    hub.toast(title, message);
    window.setTimeout(() => window.location.reload(), 450);
  };

  document.querySelectorAll('[data-admin-tab]').forEach((button) => {
    button.addEventListener('click', () => {
      const tab = button.dataset.adminTab;
      document.querySelectorAll('[data-admin-tab]').forEach((item) => item.classList.toggle('active', item === button));
      document.querySelectorAll('[data-admin-panel]').forEach((panel) => { panel.hidden = panel.dataset.adminPanel !== tab; });
      document.querySelectorAll('[data-admin-nav-tab]').forEach((item) => {
        const current = item.dataset.adminNavTab === tab;
        item.classList.toggle('active', current);
        if (current) item.setAttribute('aria-current', 'page');
        else item.removeAttribute('aria-current');
      });
      const next = new URL(window.location.href); next.searchParams.set('tab', tab); history.replaceState({}, '', next);
    });
  });

  const testDialog = document.querySelector('[data-test-dialog]');
  const testForm = document.querySelector('[data-test-form]');
  const archiveTestButton = testForm.querySelector('[data-archive-test]');
  function openTest(id = null) {
    testForm.reset();
    testForm.elements.id.value = id || '';
    testForm.elements.time_limit_minutes.value = 30;
    testForm.elements.pass_mark_percent.value = 80;
    testForm.elements.max_attempts.value = 1;
    testForm.elements.questions_per_attempt.value = 0;
    testForm.elements.max_focus_violations.value = 3;
    testForm.elements.randomize_questions.checked = true;
    testForm.elements.randomize_options.checked = true;
    testForm.elements.require_fullscreen.checked = true;
    testForm.elements.status.value = 'draft';
    const test = id ? byId(testData.tests, id) : null;
    if (test) {
      ['title', 'description', 'instructions', 'time_limit_minutes', 'pass_mark_percent', 'max_attempts', 'questions_per_attempt', 'max_focus_violations', 'status'].forEach((name) => { testForm.elements[name].value = test[name] ?? ''; });
      ['randomize_questions', 'randomize_options', 'require_fullscreen'].forEach((name) => { testForm.elements[name].checked = Boolean(test[name]); });
    }
    testForm.querySelector('[data-test-dialog-title]').textContent = test ? 'Edit test' : 'Create a test';
    archiveTestButton.hidden = !test || test.status === 'archived';
    hub.showDialog(testDialog);
  }
  document.querySelector('[data-new-test]')?.addEventListener('click', () => openTest());
  document.querySelectorAll('[data-edit-test]').forEach((button) => button.addEventListener('click', () => openTest(button.dataset.editTest)));
  testForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    const id = Number(testForm.elements.id.value) || null;
    const submit = testForm.querySelector('[type="submit"]');
    setBusy(submit, true);
    const payload = {
      title: testForm.elements.title.value,
      description: testForm.elements.description.value,
      instructions: testForm.elements.instructions.value,
      time_limit_minutes: Number(testForm.elements.time_limit_minutes.value),
      pass_mark_percent: Number(testForm.elements.pass_mark_percent.value),
      max_attempts: Number(testForm.elements.max_attempts.value),
      questions_per_attempt: Number(testForm.elements.questions_per_attempt.value),
      max_focus_violations: Number(testForm.elements.max_focus_violations.value),
      status: testForm.elements.status.value,
      randomize_questions: testForm.elements.randomize_questions.checked,
      randomize_options: testForm.elements.randomize_options.checked,
      require_fullscreen: testForm.elements.require_fullscreen.checked,
    };
    try {
      await hub.api(id ? `/api/admin/tests/${id}` : '/api/admin/tests', { method: 'POST', body: payload });
      successReload(id ? 'Test updated' : 'Test created', id ? 'The new settings are live.' : 'Add questions before publishing it.');
    } catch (error) { hub.toast('Could not save test', error.message, 'error', 5500); setBusy(submit, false); }
  });
  archiveTestButton.addEventListener('click', async () => {
    const id = Number(testForm.elements.id.value);
    if (!id || !await hub.confirm({ title: 'Archive this test?', message: 'Existing results remain available, but no new attempts can begin.', confirmLabel: 'Archive test', danger: true })) return;
    try { await hub.api(`/api/admin/tests/${id}/archive`, { method: 'POST', body: {} }); successReload('Test archived', 'Existing records have been preserved.'); }
    catch (error) { hub.toast('Could not archive test', error.message, 'error'); }
  });

  const integrityDialog = document.querySelector('[data-integrity-dialog]');
  const integrityForm = document.querySelector('[data-integrity-form]');
  const syncIntegrityRule = (card) => {
    if (!card) return;
    const classification = card.querySelector('[data-integrity-classification]')?.value || 'review';
    card.classList.remove('classification-record', 'classification-review', 'classification-breach');
    card.classList.add(`classification-${classification}`);
    const counts = card.querySelector('[data-integrity-counts]');
    if (counts) {
      counts.disabled = classification === 'record';
      if (classification === 'record') counts.checked = false;
    }
    const autoSubmit = card.querySelector('[data-integrity-auto-submit]');
    if (autoSubmit) {
      autoSubmit.disabled = classification !== 'breach';
      if (classification !== 'breach') autoSubmit.checked = false;
    }
  };
  const applyIntegrityRulesToForm = (rules = []) => {
    const byEvent = new Map(rules.map((rule) => [rule.event_type, rule]));
    integrityForm?.querySelectorAll('[data-integrity-rule]').forEach((card) => {
      const rule = byEvent.get(card.dataset.eventType);
      if (rule) {
        card.querySelector('[data-integrity-classification]').value = rule.classification;
        card.querySelector('[data-integrity-counts]').checked = Boolean(rule.counts_toward_limit);
        card.querySelector('[data-integrity-auto-submit]').checked = Boolean(rule.auto_submit);
      }
      syncIntegrityRule(card);
    });
  };
  document.querySelector('[data-integrity-settings]')?.addEventListener('click', () => {
    applyIntegrityRulesToForm(testData.integrity_rules);
    if (integrityDialog) hub.showDialog(integrityDialog);
  });
  integrityForm?.querySelectorAll('[data-integrity-classification]').forEach((select) => {
    select.addEventListener('change', () => syncIntegrityRule(select.closest('[data-integrity-rule]')));
  });
  integrityForm?.querySelector('[data-integrity-restore-default]')?.addEventListener('click', async (event) => {
    const confirmed = await hub.confirm({
      title: 'Restore the original anti-cheat settings?',
      message: 'This replaces every current response, focus-limit choice and automatic-submission choice with the original ERC Hub defaults. Existing test history is unchanged.',
      confirmLabel: 'Restore defaults',
    });
    if (!confirmed) return;
    const button = event.currentTarget;
    setBusy(button, true);
    try {
      const response = await hub.api('/api/admin/tests/integrity-rules/restore-defaults', { method: 'POST', body: {} });
      testData.integrity_rules = response.rules;
      applyIntegrityRulesToForm(response.rules);
      hub.toast('Defaults restored', 'The original anti-cheat responses are active again.');
    } catch (error) {
      hub.toast('Defaults were not restored', error.message, 'error', 6000);
    } finally {
      setBusy(button, false);
    }
  });
  integrityForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const submit = integrityForm.querySelector('[type="submit"]');
    const rules = [...integrityForm.querySelectorAll('[data-integrity-rule]')].map((card) => ({
      event_type: card.dataset.eventType,
      classification: card.querySelector('[data-integrity-classification]').value,
      counts_toward_limit: card.querySelector('[data-integrity-counts]').checked,
      auto_submit: card.querySelector('[data-integrity-auto-submit]').checked,
    }));
    setBusy(submit, true);
    try {
      const response = await hub.api('/api/admin/tests/integrity-rules', { method: 'POST', body: { rules } });
      testData.integrity_rules = response.rules;
      applyIntegrityRulesToForm(response.rules);
      hub.closeDialog(integrityDialog);
      hub.toast('Anti-cheat rules saved', 'New test signals will use these review and breach settings.');
    } catch (error) {
      hub.toast('Anti-cheat rules were not saved', error.message, 'error', 6000);
    } finally {
      setBusy(submit, false);
    }
  });

  const questionDialog = document.querySelector('[data-question-dialog]');
  const questionForm = document.querySelector('[data-question-form]');
  const questionCategoriesData = () => Array.isArray(testData.categories) ? testData.categories : [];
  const questionCategoryById = (id) => questionCategoriesData().find((category) => Number(category.id) === Number(id)) || null;
  const createQuestionCategoryGlyph = (allCategories = false) => {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.classList.add('question-category-glyph');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('aria-hidden', 'true');
    const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
    path.setAttribute('d', allCategories
      ? 'M4 4h7v7H4zM13 4h7v7h-7zM4 13h7v7H4zM13 13h7v7h-7z'
      : 'M3.5 7.5V6a2 2 0 0 1 2-2h4l2 2h7a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2h-13a2 2 0 0 1-2-2V7.5Z');
    svg.append(path);
    return svg;
  };
  const questionCategoryRoot = (categoryId) => {
    let category = questionCategoryById(categoryId);
    const visited = new Set();
    while (category && category.parent_id !== null && !visited.has(Number(category.id))) {
      visited.add(Number(category.id));
      const parent = questionCategoryById(category.parent_id);
      if (!parent) break;
      category = parent;
    }
    return category;
  };
  const questionCategoryTone = (categoryId) => {
    const category = questionCategoryRoot(categoryId);
    const roots = questionCategoriesData().filter((item) => item.parent_id === null);
    return Math.max(0, roots.findIndex((root) => Number(root.id) === Number(category?.id))) % 6;
  };
  const defaultQuestionCategoryId = () => questionCategoriesData().find((category) => Number(category.depth) === 0 && String(category.name).toLowerCase() === 'general')?.id
    || questionCategoriesData()[0]?.id || '';
  const questionCategoryPath = (id) => questionCategoryById(id)?.path || questionCategoryById(id)?.name || 'General';
  const questionCategoryDescendants = (id) => {
    const descendants = new Set([Number(id)]);
    let changed = true;
    while (changed) {
      changed = false;
      questionCategoriesData().forEach((category) => {
        if (category.parent_id !== null && descendants.has(Number(category.parent_id)) && !descendants.has(Number(category.id))) {
          descendants.add(Number(category.id));
          changed = true;
        }
      });
    }
    return descendants;
  };
  const questionHasCollapsedAncestor = (categoryId, collapsedIds) => {
    let parentId = questionCategoryById(categoryId)?.parent_id;
    const visited = new Set();
    while (parentId !== null && parentId !== undefined && !visited.has(Number(parentId))) {
      if (collapsedIds.has(String(parentId))) return true;
      visited.add(Number(parentId));
      parentId = questionCategoryById(parentId)?.parent_id;
    }
    return false;
  };
  const expandQuestionAncestors = (categoryId, collapsedIds) => {
    let parentId = questionCategoryById(categoryId)?.parent_id;
    const visited = new Set();
    let changed = false;
    while (parentId !== null && parentId !== undefined && !visited.has(Number(parentId))) {
      changed = collapsedIds.delete(String(parentId)) || changed;
      visited.add(Number(parentId));
      parentId = questionCategoryById(parentId)?.parent_id;
    }
    return changed;
  };
  const questionLinkTrees = new WeakMap();
  function refreshQuestionCategoryLinks(container, itemSelector, categoryIdKey, branchInset) {
    if (!container) return;
    let tree = questionLinkTrees.get(container);
    if (!tree) {
      const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
      svg.classList.add('question-tree-links');
      svg.setAttribute('aria-hidden', 'true');
      container.prepend(svg);
      tree = { svg, container, queued: false, items: [], observer: null, itemSelector, categoryIdKey, branchInset };
      tree.draw = () => {
        if (!container.isConnected) return;
        const containerRect = container.getBoundingClientRect();
        if (containerRect.width < 1) return;
        const itemsById = new Map();
        tree.items.forEach((item) => {
          if (item.hidden || item.getClientRects().length === 0) return;
          const id = Number(item.dataset[tree.categoryIdKey]);
          if (id > 0) itemsById.set(id, item);
        });
        const childrenByParent = new Map();
        itemsById.forEach((item, id) => {
          const parentId = Number(questionCategoryById(id)?.parent_id);
          if (!parentId || !itemsById.has(parentId)) return;
          if (!childrenByParent.has(parentId)) childrenByParent.set(parentId, []);
          childrenByParent.get(parentId).push(item);
        });
        const documentFragment = document.createDocumentFragment();
        const top = (element) => element.getBoundingClientRect().top - containerRect.top + container.scrollTop;
        const left = (element) => element.getBoundingClientRect().left - containerRect.left + container.scrollLeft;
        childrenByParent.forEach((children, parentId) => {
          const parent = itemsById.get(parentId);
          const trunkX = Math.round(Math.min(...children.map(left)) - tree.branchInset);
          const startY = Math.round(top(parent) + parent.getBoundingClientRect().height - 1);
          const childCenters = children.map((child) => Math.round(top(child) + child.getBoundingClientRect().height / 2));
          const endY = Math.max(...childCenters);
          if (endY <= startY) return;
          const segments = [`M ${trunkX} ${startY} V ${endY}`];
          children.forEach((child, index) => segments.push(`M ${trunkX} ${childCenters[index]} H ${Math.round(left(child) - 2)}`));
          const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
          path.setAttribute('d', segments.join(' '));
          path.setAttribute('stroke', getComputedStyle(parent).getPropertyValue('--question-accent').trim() || '#168b7a');
          documentFragment.append(path);
        });
        const height = Math.max(container.scrollHeight, container.clientHeight);
        tree.svg.setAttribute('viewBox', `0 0 ${Math.max(1, container.clientWidth)} ${Math.max(1, height)}`);
        tree.svg.style.width = `${container.clientWidth}px`;
        tree.svg.style.height = `${height}px`;
        tree.svg.replaceChildren(documentFragment);
        container.classList.add('has-category-links');
      };
      tree.schedule = () => {
        if (tree.queued) return;
        tree.queued = true;
        requestAnimationFrame(() => { tree.queued = false; tree.draw(); });
      };
      if (typeof ResizeObserver !== 'undefined') tree.observer = new ResizeObserver(tree.schedule);
      window.addEventListener('resize', tree.schedule);
      questionLinkTrees.set(container, tree);
    }
    tree.itemSelector = itemSelector;
    tree.categoryIdKey = categoryIdKey;
    tree.branchInset = branchInset;
    if (tree.svg.parentElement !== container) container.prepend(tree.svg);
    tree.items = [...container.querySelectorAll(itemSelector)];
    tree.observer?.disconnect();
    tree.observer?.observe(container);
    tree.items.forEach((item) => tree.observer?.observe(item));
    tree.schedule();
  }
  const questionType = questionForm.elements.question_type;
  const archiveQuestionDialog = questionForm.querySelector('[data-archive-question-dialog]');
  const questionCategoryChoice = questionForm.elements.category_choice;
  const questionNewCategory = questionForm.elements.new_category;
  const questionNewCategoryField = questionForm.querySelector('[data-question-new-category]');
  const choiceEditor = hub.createChoiceEditor({
    container: questionForm.querySelector('[data-choice-lines]'),
    addButton: questionForm.querySelector('[data-add-answer]'),
    typeSelect: questionType,
    marked: true,
  });
  function updateQuestionCategoryField() {
    const creating = questionCategoryChoice.value === '__new__';
    questionNewCategoryField.hidden = !creating;
    questionNewCategory.required = creating;
    if (!creating) questionNewCategory.value = '';
  }
  function updateQuestionFields() {
    const type = questionType.value;
    const choiceQuestion = ['single', 'multiple'].includes(type);
    questionForm.querySelector('[data-choice-options]').hidden = !choiceQuestion;
    questionForm.querySelector('[data-correct-boolean]').hidden = type !== 'true_false';
    questionForm.querySelector('[data-correct-text]').hidden = type !== 'text';
    choiceEditor.setActive(choiceQuestion);
  }
  questionType.addEventListener('change', updateQuestionFields);
  questionCategoryChoice.addEventListener('change', () => {
    updateQuestionCategoryField();
    if (questionCategoryChoice.value === '__new__') window.setTimeout(() => questionNewCategory.focus(), 20);
  });
  function openQuestion(id = null) {
    questionForm.reset();
    questionForm.elements.id.value = id || '';
    questionForm.elements.points.value = 1;
    questionCategoryChoice.value = String(defaultQuestionCategoryId());
    questionNewCategory.value = '';
    const question = id ? byId(testData.questions, id) : null;
    if (question) {
      questionForm.elements.question_text.value = question.question_text;
      questionForm.elements.question_type.value = question.question_type;
      questionCategoryChoice.value = String(question.category_id || defaultQuestionCategoryId());
      questionForm.elements.points.value = question.points;
      questionForm.elements.tags.value = question.tags || '';
      questionForm.elements.explanation.value = question.explanation || '';
      if (question.question_type === 'true_false') questionForm.elements.correct_boolean.value = question.correct_answers?.[0] || 'true';
      if (question.question_type === 'text') questionForm.elements.correct_text.value = (question.correct_answers || []).join('\n');
    }
    choiceEditor.load(question?.options || [], question?.correct_answers || []);
    questionForm.querySelector('[data-question-dialog-title]').textContent = question ? 'Edit question' : 'Create a question';
    archiveQuestionDialog.hidden = !question || !question.active;
    updateQuestionFields();
    updateQuestionCategoryField();
    hub.showDialog(questionDialog);
  }
  document.querySelector('[data-new-question]')?.addEventListener('click', () => openQuestion());
  document.querySelectorAll('[data-edit-question]').forEach((button) => button.addEventListener('click', () => openQuestion(button.dataset.editQuestion)));
  questionForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    const id = Number(questionForm.elements.id.value) || null;
    const type = questionForm.elements.question_type.value;
    const choiceQuestion = ['single', 'multiple'].includes(type);
    if (choiceQuestion && !choiceEditor.validate()) return;
    const choice = choiceQuestion ? choiceEditor.values() : { options: [], correct_answers: [] };
    let correct = [];
    if (choiceQuestion) correct = choice.correct_answers;
    else if (type === 'true_false') correct = [questionForm.elements.correct_boolean.value];
    else correct = lines(questionForm.elements.correct_text.value);
    const payload = {
      question_text: questionForm.elements.question_text.value,
      question_type: type,
      category_id: questionCategoryChoice.value === '__new__' ? null : Number(questionCategoryChoice.value),
      category: questionCategoryChoice.value === '__new__' ? questionNewCategory.value : (questionCategoryById(questionCategoryChoice.value)?.name || 'General'),
      points: Number(questionForm.elements.points.value),
      tags: questionForm.elements.tags.value,
      explanation: questionForm.elements.explanation.value,
      options: choice.options,
      correct_answers: correct,
    };
    const submit = questionForm.querySelector('[type="submit"]'); setBusy(submit, true);
    try {
      await hub.api(id ? `/api/admin/questions/${id}` : '/api/admin/questions', { method: 'POST', body: payload });
      successReload(id ? 'Question updated' : 'Question created', 'The question bank has been refreshed.');
    } catch (error) { hub.toast('Could not save question', error.message, 'error', 5500); setBusy(submit, false); }
  });
  async function archiveQuestion(id) {
    if (!await hub.confirm({ title: 'Archive this question?', message: 'It will stop appearing in new attempts. Existing attempt snapshots remain intact.', confirmLabel: 'Archive question', danger: true })) return;
    try { await hub.api(`/api/admin/questions/${id}/archive`, { method: 'POST', body: {} }); successReload('Question archived', 'Past attempts remain unchanged.'); }
    catch (error) { hub.toast('Could not archive question', error.message, 'error', 5500); }
  }
  archiveQuestionDialog.addEventListener('click', () => archiveQuestion(Number(questionForm.elements.id.value)));
  document.querySelectorAll('[data-archive-question]').forEach((button) => button.addEventListener('click', () => archiveQuestion(Number(button.dataset.archiveQuestion))));

  const linkDialog = document.querySelector('[data-question-link-dialog]');
  const linkForm = document.querySelector('[data-question-link-form]');
  const checkboxList = linkForm.querySelector('[data-question-checkbox-list]');
  const questionPickerRail = linkForm.querySelector('[data-question-picker-category-rail]');
  const questionPickerSearch = linkForm.querySelector('[data-link-question-search]');
  const questionPickerSelectedToggle = linkForm.querySelector('[data-link-question-selected]');
  let linkedSelection = new Set();
  let activePickerCategory = '';
  let pickerSelectedOnly = false;
  const pickerExpandedStorageKey = 'erc-test-question-picker-expanded-categories';
  const pickerCollapsedParentsKey = 'erc-test-question-picker-collapsed-parents';
  let pickerExpandedCategories = new Set();
  let pickerCollapsedParents = new Set();
  try {
    const storedPickerCategories = JSON.parse(window.sessionStorage.getItem(pickerExpandedStorageKey) || '[]');
    if (Array.isArray(storedPickerCategories)) pickerExpandedCategories = new Set(storedPickerCategories.map(String));
    const storedPickerParents = JSON.parse(window.sessionStorage.getItem(pickerCollapsedParentsKey) || '[]');
    if (Array.isArray(storedPickerParents)) pickerCollapsedParents = new Set(storedPickerParents.map(String));
  } catch { /* A fresh session simply starts with every category collapsed. */ }
  const savePickerExpandedCategories = () => {
    try { window.sessionStorage.setItem(pickerExpandedStorageKey, JSON.stringify([...pickerExpandedCategories])); } catch { /* Session storage can be unavailable. */ }
  };
  const savePickerCollapsedParents = () => {
    try { window.sessionStorage.setItem(pickerCollapsedParentsKey, JSON.stringify([...pickerCollapsedParents])); } catch { /* Session storage can be unavailable. */ }
  };
  const activePickerQuestions = () => testData.questions.filter((question) => question.active).sort((left, right) => {
    const leftOrder = Number(left.display_order) || 0;
    const rightOrder = Number(right.display_order) || 0;
    if (leftOrder > 0 && rightOrder > 0) return leftOrder - rightOrder;
    if (leftOrder > 0) return -1;
    if (rightOrder > 0) return 1;
    return 0;
  });
  const pickerCategoryId = (question) => String(Number(question.category_id || defaultQuestionCategoryId()));
  const pickerCategoryRecord = (categoryId) => questionCategoryById(categoryId) || {
    id: Number(categoryId), name: 'General', path: 'General', depth: 0, parent_id: null,
  };
  const pickerCategories = () => questionCategoriesData().filter((category) => pickerBranchQuestions(category.id).length > 0);
  const pickerDirectQuestions = (categoryId) => activePickerQuestions().filter((question) => Number(pickerCategoryId(question)) === Number(categoryId));
  function pickerBranchQuestions(categoryId) {
    const branchIds = questionCategoryDescendants(categoryId);
    return activePickerQuestions().filter((question) => branchIds.has(Number(pickerCategoryId(question))));
  }
  const pickerDirectSelected = (categoryId) => pickerDirectQuestions(categoryId).filter((question) => linkedSelection.has(Number(question.id))).length;
  const pickerBranchSelected = (categoryId) => pickerBranchQuestions(categoryId).filter((question) => linkedSelection.has(Number(question.id))).length;
  const pickerHasChildren = (categoryId) => questionCategoriesData().some((category) => Number(category.parent_id) === Number(categoryId));
  const createPickerParentToggle = (category) => {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'question-parent-toggle';
    button.dataset.pickerParentToggle = String(category.id);
    const expanded = !pickerCollapsedParents.has(String(category.id));
    button.setAttribute('aria-expanded', expanded ? 'true' : 'false');
    button.setAttribute('aria-label', `${expanded ? 'Collapse' : 'Expand'} subcategories under ${category.name}`);
    button.title = `${expanded ? 'Collapse' : 'Expand'} subcategories`;
    const chevron = document.createElement('span');
    chevron.className = 'ui-chevron';
    chevron.setAttribute('aria-hidden', 'true');
    button.append(chevron);
    button.addEventListener('click', (event) => {
      event.preventDefault();
      event.stopPropagation();
      const id = String(category.id);
      if (pickerCollapsedParents.has(id)) pickerCollapsedParents.delete(id); else pickerCollapsedParents.add(id);
      savePickerCollapsedParents();
      renderQuestionChoices();
    });
    return button;
  };

  function updateSelectionCount() {
    linkForm.querySelector('[data-question-selection-count]').textContent = `${linkedSelection.size} selected`;
    const selectedCount = linkForm.querySelector('[data-link-selected-count]');
    if (selectedCount) selectedCount.textContent = String(linkedSelection.size);
    checkboxList.querySelectorAll('[data-picker-category]').forEach((group) => {
      const categoryId = group.dataset.pickerCategory;
      const selected = pickerDirectSelected(categoryId);
      const total = pickerDirectQuestions(categoryId).length;
      const count = group.querySelector('[data-picker-category-selection]');
      if (count) count.textContent = `${selected} of ${total} selected`;
      group.classList.toggle('has-selection', selected > 0);
      const clear = group.querySelector('[data-picker-category-clear]');
      if (clear) clear.disabled = selected === 0;
      const selectAll = group.querySelector('[data-picker-category-select]');
      if (selectAll) selectAll.disabled = selected === total;
    });
    questionPickerRail?.querySelectorAll('[data-picker-category-filter]').forEach((button) => {
      const categoryId = button.dataset.pickerCategoryFilter;
      const count = button.querySelector('[data-picker-rail-count]');
      if (!count) return;
      if (categoryId === '') {
        count.textContent = `${activePickerQuestions().length} questions · ${linkedSelection.size} selected`;
      } else {
        count.textContent = `${pickerBranchQuestions(categoryId).length} questions · ${pickerBranchSelected(categoryId)} selected`;
      }
    });
  }

  function createPickerRailButton(category = null) {
    const categoryId = category ? String(category.id) : '';
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'question-picker-category-tab';
    button.dataset.pickerCategoryFilter = categoryId;
    if (category) {
      button.dataset.categoryTone = String(questionCategoryTone(category.id));
      button.dataset.categoryDepth = String(category.depth || 0);
      button.style.setProperty('--question-picker-tree-indent', `${Math.min(12, Number(category.depth) || 0) * 15}px`);
      button.title = category.path || category.name;
    }
    button.classList.toggle('is-active', activePickerCategory === categoryId);
    const mark = document.createElement('span');
    mark.className = 'question-picker-category-tab-mark';
    mark.append(createQuestionCategoryGlyph(!category));
    const copy = document.createElement('span');
    const strong = document.createElement('strong');
    strong.textContent = category ? category.name : 'All categories';
    const small = document.createElement('small');
    small.dataset.pickerRailCount = '';
    copy.append(strong);
    if (category) {
      const hierarchy = document.createElement('em');
      hierarchy.className = 'question-picker-category-tab-path';
      hierarchy.textContent = Number(category.depth) > 0
        ? `Inside ${questionCategoryById(category.parent_id)?.name || 'parent category'}`
        : 'Top-level category';
      copy.append(hierarchy);
    }
    copy.append(small);
    button.append(mark, copy);
    button.addEventListener('click', () => {
      activePickerCategory = categoryId;
      if (categoryId !== '' && expandQuestionAncestors(categoryId, pickerCollapsedParents)) savePickerCollapsedParents();
      renderQuestionChoices();
    });
    return button;
  }

  function renderPickerRail() {
    if (!questionPickerRail) return;
    questionPickerRail.replaceChildren(createPickerRailButton());
    pickerCategories().forEach((category) => questionPickerRail.append(createPickerRailButton(category)));
    refreshQuestionCategoryLinks(questionPickerRail, ':scope > [data-picker-category-filter]', 'pickerCategoryFilter', 10);
  }

  function renderQuestionChoices() {
    const filter = questionPickerSearch?.value.trim().toLowerCase() || '';
    checkboxList.replaceChildren();
    renderPickerRail();
    const activeBranch = activePickerCategory === '' ? null : questionCategoryDescendants(activePickerCategory);
    const visibleQuestions = activePickerQuestions().filter((question) => {
      const categoryId = pickerCategoryId(question);
      const searchable = `${question.question_text} ${questionCategoryPath(categoryId)} ${question.tags || ''} ${question.question_type || ''}`.toLowerCase();
      return (!activeBranch || activeBranch.has(Number(categoryId)))
        && (!pickerSelectedOnly || linkedSelection.has(Number(question.id)))
        && (filter === '' || searchable.includes(filter));
    });
    const groupedQuestions = new Map();
    visibleQuestions.forEach((question) => {
      const categoryId = pickerCategoryId(question);
      if (!groupedQuestions.has(categoryId)) groupedQuestions.set(categoryId, []);
      groupedQuestions.get(categoryId).push(question);
    });
    const categoryOrder = new Map(questionCategoriesData().map((category, index) => [Number(category.id), index]));
    const sortedGroups = [...groupedQuestions.entries()].sort(([left], [right]) => (categoryOrder.get(Number(left)) ?? 999999) - (categoryOrder.get(Number(right)) ?? 999999));
    if (sortedGroups.length === 0) {
      const empty = document.createElement('div');
      empty.className = 'question-picker-empty';
      const strong = document.createElement('strong');
      strong.textContent = pickerSelectedOnly ? 'No selected questions match' : 'No questions match';
      const small = document.createElement('small');
      small.textContent = 'Try another category or change the search wording.';
      empty.append(strong, small);
      checkboxList.append(empty);
      refreshQuestionCategoryLinks(checkboxList, ':scope > [data-picker-category], :scope > .question-picker-branch', 'pickerCategory', 15);
      updateSelectionCount();
      return;
    }
    const visibleAncestorIds = new Set();
    sortedGroups.forEach(([categoryId]) => {
      let parentId = questionCategoryById(categoryId)?.parent_id;
      const visited = new Set();
      while (parentId !== null && parentId !== undefined && !visited.has(Number(parentId))) {
        visited.add(Number(parentId));
        visibleAncestorIds.add(Number(parentId));
        parentId = questionCategoryById(parentId)?.parent_id;
      }
    });
    const displayGroups = questionCategoriesData()
      .filter((category) => groupedQuestions.has(String(category.id)) || visibleAncestorIds.has(Number(category.id)))
      .map((category) => [String(category.id), groupedQuestions.get(String(category.id)) || null]);
    sortedGroups.forEach(([categoryId, questions]) => {
      if (!categoryOrder.has(Number(categoryId))) displayGroups.push([categoryId, questions]);
    });
    displayGroups.forEach(([categoryId, questions]) => {
      const category = pickerCategoryRecord(categoryId);
      if (questionHasCollapsedAncestor(categoryId, pickerCollapsedParents)) return;
      if (!questions) {
        const branch = document.createElement('div');
        branch.className = 'question-picker-branch';
        branch.dataset.pickerCategory = String(categoryId);
        branch.dataset.categoryTone = String(questionCategoryTone(categoryId));
        branch.dataset.categoryDepth = String(category.depth || 0);
        branch.style.setProperty('--question-picker-tree-indent', `${Math.min(12, Number(category.depth) || 0) * 18}px`);
        const mark = document.createElement('span');
        mark.className = 'question-picker-category-mark';
        mark.append(createQuestionCategoryGlyph());
        const heading = document.createElement('span');
        heading.className = 'question-picker-category-heading';
        const kicker = document.createElement('small');
        kicker.textContent = Number(category.depth) > 0
          ? `LEVEL ${Number(category.depth) + 1} · INSIDE ${questionCategoryById(category.parent_id)?.path || 'PARENT CATEGORY'}`
          : 'LEVEL 1 · TOP-LEVEL CATEGORY';
        const name = document.createElement('strong');
        name.textContent = category.name;
        heading.append(kicker, name);
        const label = document.createElement('span');
        label.className = 'question-picker-branch-label';
        label.textContent = 'Parent section';
        branch.append(mark, heading, label, createPickerParentToggle(category));
        checkboxList.append(branch);
        return;
      }
      const details = document.createElement('details');
      details.className = 'question-picker-category';
      details.dataset.pickerCategory = String(categoryId);
      details.dataset.categoryTone = String(questionCategoryTone(categoryId));
      details.dataset.categoryDepth = String(category.depth || 0);
      details.style.setProperty('--question-picker-tree-indent', `${Math.min(12, Number(category.depth) || 0) * 18}px`);
      details.open = pickerExpandedCategories.has(String(categoryId));
      details.addEventListener('toggle', () => {
        if (details.open) pickerExpandedCategories.add(String(categoryId)); else pickerExpandedCategories.delete(String(categoryId));
        savePickerExpandedCategories();
      });

      const summary = document.createElement('summary');
      const identity = document.createElement('span');
      identity.className = 'question-picker-category-identity';
      const mark = document.createElement('span');
      mark.className = 'question-picker-category-mark';
      mark.append(createQuestionCategoryGlyph());
      const heading = document.createElement('span');
      heading.className = 'question-picker-category-heading';
      const kicker = document.createElement('small');
      kicker.textContent = Number(category.depth) > 0
        ? `LEVEL ${Number(category.depth) + 1} · INSIDE ${questionCategoryById(category.parent_id)?.path || 'PARENT CATEGORY'}`
        : 'LEVEL 1 · TOP-LEVEL CATEGORY';
      const name = document.createElement('strong');
      name.textContent = category.name;
      heading.append(kicker, name);
      identity.append(mark, heading);
      const summaryEnd = document.createElement('span');
      summaryEnd.className = 'question-picker-category-summary-end';
      const selected = document.createElement('span');
      selected.className = 'question-picker-category-selected';
      selected.dataset.pickerCategorySelection = '';
      const chevron = document.createElement('span');
      chevron.className = 'disclosure-chevron';
      chevron.setAttribute('aria-hidden', 'true');
      const chevronIcon = document.createElement('span');
      chevronIcon.className = 'ui-chevron';
      chevron.append(chevronIcon);
      summaryEnd.append(selected);
      if (pickerHasChildren(categoryId)) summaryEnd.append(createPickerParentToggle(category));
      summaryEnd.append(chevron);
      summary.append(identity, summaryEnd);

      const actions = document.createElement('div');
      actions.className = 'question-picker-category-actions';
      const description = document.createElement('span');
      description.textContent = `${questions.length} matching question${questions.length === 1 ? '' : 's'}`;
      const actionButtons = document.createElement('span');
      const selectAll = document.createElement('button');
      selectAll.type = 'button';
      selectAll.className = 'text-button';
      selectAll.dataset.pickerCategorySelect = '';
      selectAll.textContent = 'Select category';
      selectAll.addEventListener('click', () => {
        pickerDirectQuestions(categoryId).forEach((question) => linkedSelection.add(Number(question.id)));
        renderQuestionChoices();
      });
      const clear = document.createElement('button');
      clear.type = 'button';
      clear.className = 'text-button';
      clear.dataset.pickerCategoryClear = '';
      clear.textContent = 'Clear';
      clear.addEventListener('click', () => {
        pickerDirectQuestions(categoryId).forEach((question) => linkedSelection.delete(Number(question.id)));
        renderQuestionChoices();
      });
      actionButtons.append(selectAll, clear);
      actions.append(description, actionButtons);

      const items = document.createElement('div');
      items.className = 'question-picker-items';
      questions.forEach((question) => {
        const label = document.createElement('label');
        label.dataset.search = `${question.question_text} ${category.path} ${question.tags || ''}`.toLowerCase();
        const input = document.createElement('input');
        input.type = 'checkbox';
        input.value = String(question.id);
        input.checked = linkedSelection.has(Number(question.id));
        input.addEventListener('change', () => {
          if (input.checked) linkedSelection.add(Number(question.id)); else linkedSelection.delete(Number(question.id));
          if (pickerSelectedOnly && !input.checked) renderQuestionChoices(); else updateSelectionCount();
        });
        const copy = document.createElement('span');
        const strong = document.createElement('strong');
        strong.textContent = question.question_text;
        const small = document.createElement('small');
        const points = Number(question.points);
        small.textContent = `${String(question.question_type || 'question').replaceAll('_', ' ')} · ${question.points} point${points === 1 ? '' : 's'}${question.tags ? ` · ${question.tags}` : ''}`;
        copy.append(strong, small);
        label.append(input, copy);
        items.append(label);
      });
      details.append(summary, actions, items);
      checkboxList.append(details);
    });
    refreshQuestionCategoryLinks(checkboxList, ':scope > [data-picker-category], :scope > .question-picker-branch', 'pickerCategory', 15);
    updateSelectionCount();
  }
  document.querySelectorAll('[data-link-questions]').forEach((button) => button.addEventListener('click', () => {
    const test = byId(testData.tests, button.dataset.linkQuestions);
    linkForm.elements.test_id.value = test.id;
    linkedSelection = new Set(test.question_ids.map(Number));
    activePickerCategory = '';
    pickerSelectedOnly = false;
    linkForm.querySelector('[data-question-link-title]').textContent = `Questions for ${test.title}`;
    questionPickerSearch.value = '';
    questionPickerSelectedToggle.setAttribute('aria-pressed', 'false');
    renderQuestionChoices();
    hub.showDialog(linkDialog);
  }));
  questionPickerSearch.addEventListener('input', () => renderQuestionChoices());
  questionPickerSelectedToggle.addEventListener('click', () => {
    pickerSelectedOnly = !pickerSelectedOnly;
    questionPickerSelectedToggle.setAttribute('aria-pressed', pickerSelectedOnly ? 'true' : 'false');
    renderQuestionChoices();
  });
  linkForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    const id = Number(linkForm.elements.test_id.value);
    const questionIds = [...linkedSelection];
    const submit = linkForm.querySelector('[type="submit"]'); setBusy(submit, true);
    try { await hub.api(`/api/admin/tests/${id}/questions`, { method: 'POST', body: { question_ids: questionIds } }); successReload('Question set saved', `${questionIds.length} question${questionIds.length === 1 ? '' : 's'} attached.`); }
    catch (error) { hub.toast('Could not save question set', error.message, 'error', 5500); setBusy(submit, false); }
  });

  const assignmentDialog = document.querySelector('[data-assignment-dialog]');
  const assignmentForm = document.querySelector('[data-assignment-form]');
  const selectedAssignmentContext = () => {
    const testId = Number(assignmentForm.elements.test_id.value);
    const selectedIds = new Set(
      [...assignmentForm.querySelectorAll('[name="user_ids[]"]:checked')].map((input) => Number(input.value)),
    );
    const previous = (testData.assignments || []).filter(
      (assignment) => Number(assignment.test_id) === testId && selectedIds.has(Number(assignment.user_id)),
    );
    const repeatUsers = new Set(previous.map((assignment) => Number(assignment.user_id)));
    const outstandingUsers = new Set(
      previous
        .filter((assignment) => ['assigned', 'in_progress'].includes(assignment.status))
        .map((assignment) => Number(assignment.user_id)),
    );
    return { selectedCount: selectedIds.size, repeatCount: repeatUsers.size, outstandingCount: outstandingUsers.size };
  };
  const updateAssignmentSelection = () => {
    const context = selectedAssignmentContext();
    assignmentForm.querySelector('[data-assignment-selection]').textContent = `${context.selectedCount} selected`;
    const summary = assignmentForm.querySelector('[data-assignment-repeat-summary]');
    if (context.outstandingCount > 0) {
      summary.textContent = `${context.outstandingCount} already ${context.outstandingCount === 1 ? 'has' : 'have'} this test outstanding`;
    } else if (context.repeatCount > 0) {
      summary.textContent = `${context.repeatCount} repeat assignment${context.repeatCount === 1 ? '' : 's'}`;
    } else {
      summary.textContent = '';
    }
    return context;
  };
  function openAssignment(testId = null) {
    assignmentForm.reset();
    if (testId) assignmentForm.elements.test_id.value = testId;
    updateAssignmentSelection();
    hub.showDialog(assignmentDialog);
  }
  document.querySelectorAll('[data-assign-test]').forEach((button) => button.addEventListener('click', () => openAssignment(button.dataset.assignTest || null)));
  assignmentForm.addEventListener('change', updateAssignmentSelection);
  assignmentForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    const userIds = [...assignmentForm.querySelectorAll('[name="user_ids[]"]:checked')].map((input) => Number(input.value));
    if (userIds.length === 0) {
      hub.toast('Choose at least one person', 'Select who should receive this test.', 'error');
      return;
    }
    const context = selectedAssignmentContext();
    if (context.outstandingCount > 0) {
      const confirmed = await hub.confirm({
        title: 'Assign another copy?',
        message: `${context.outstandingCount} selected ${context.outstandingCount === 1 ? 'person already has' : 'people already have'} this test assigned or in progress. The new copy will be independent and both will remain available.`,
        confirmLabel: 'Create another copy',
      });
      if (!confirmed) return;
    }
    const submit = assignmentForm.querySelector('[type="submit"]'); setBusy(submit, true, 'Assigning…');
    try {
      const response = await hub.api('/api/admin/assignments', { method: 'POST', body: { test_id: Number(assignmentForm.elements.test_id.value), user_ids: userIds, due_at: assignmentForm.elements.due_at.value || null } });
      const repeats = Number(response.data.repeated) || 0;
      successReload('Tests assigned', `${response.data.created} user${response.data.created === 1 ? '' : 's'} notified.${repeats > 0 ? ` ${repeats} received another independent copy.` : ''}`);
    } catch (error) { hub.toast('Could not create assignments', error.message, 'error', 5500); setBusy(submit, false); }
  });
  document.querySelectorAll('[data-revoke-assignment]').forEach((button) => button.addEventListener('click', async () => {
    if (!await hub.confirm({ title: 'Revoke this assignment?', message: 'Any open attempt will end immediately. Existing submitted results remain in the audit record.', confirmLabel: 'Revoke assignment', danger: true })) return;
    try { await hub.api(`/api/admin/assignments/${button.dataset.revokeAssignment}/revoke`, { method: 'POST', body: {} }); successReload('Assignment revoked', 'The user has been notified.'); }
    catch (error) { hub.toast('Could not revoke assignment', error.message, 'error'); }
  }));

  const assignmentSearch = document.querySelector('[data-assignment-search]');
  const assignmentTestFilter = document.querySelector('[data-assignment-test-filter]');
  const assignmentStatusFilter = document.querySelector('[data-assignment-status-filter]');
  function filterAssignments() {
    if (!assignmentSearch || !assignmentTestFilter || !assignmentStatusFilter) return;
    const search = assignmentSearch.value.trim().toLowerCase();
    const testId = assignmentTestFilter.value;
    const status = assignmentStatusFilter.value;
    let visibleRows = 0;
    let visibleGroups = 0;
    document.querySelectorAll('[data-assignment-group]').forEach((group) => {
      const testMatches = !testId || group.dataset.testId === testId;
      let groupRows = 0;
      group.querySelectorAll('[data-assignment-row]').forEach((row) => {
        const matches = testMatches
          && (!status || row.dataset.status === status)
          && (!search || (row.dataset.search || '').includes(search));
        row.hidden = !matches;
        if (matches) { groupRows += 1; visibleRows += 1; }
      });
      const hasAssignments = group.querySelector('[data-assignment-row]') !== null;
      const groupVisible = testMatches && (groupRows > 0 || (!hasAssignments && !search && !status));
      group.hidden = !groupVisible;
      if (groupVisible) {
        visibleGroups += 1;
        if (search || status || testId) group.open = true;
      }
    });
    const empty = document.querySelector('[data-assignment-filter-empty]');
    if (empty) empty.hidden = visibleGroups > 0 || visibleRows > 0;
  }
  [assignmentSearch, assignmentTestFilter, assignmentStatusFilter].forEach((control) => control?.addEventListener(control === assignmentSearch ? 'input' : 'change', filterAssignments));
  document.querySelector('[data-open-progression]')?.addEventListener('click', () => {
    const person = document.querySelector('[data-progression-person]');
    if (person?.value) window.location.href = hub.url(`/admin/tests/progression/${person.value}`);
  });

  const resultsDialog = document.querySelector('[data-assignment-results-dialog]');
  const formatDateTime = (value) => value ? new Intl.DateTimeFormat('en-GB', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value)) : 'Not submitted';
  const formatDuration = (seconds) => {
    const value = Math.max(0, Number(seconds) || 0);
    const minutes = Math.floor(value / 60);
    const remainder = value % 60;
    return minutes ? `${minutes}m ${remainder}s` : `${remainder}s`;
  };
  document.querySelectorAll('[data-assignment-history]').forEach((button) => button.addEventListener('click', () => {
    const assignment = byId(testData.assignments, button.dataset.assignmentHistory);
    if (!assignment || !resultsDialog) return;
    const attempts = assignment.attempt_history || [];
    const clearHistory = resultsDialog.querySelector('[data-clear-assignment-history]');
    if (clearHistory) {
      clearHistory.hidden = attempts.length === 0;
      clearHistory.dataset.assignmentId = assignment.id;
      clearHistory.dataset.assignmentName = assignment.display_name || assignment.username;
      clearHistory.dataset.testTitle = assignment.title;
      clearHistory.dataset.attemptCount = attempts.length;
    }
    const progressionReport = resultsDialog.querySelector('[data-progression-report]');
    if (progressionReport) progressionReport.href = hub.url(`/admin/tests/progression/${assignment.user_id}`);
    resultsDialog.querySelector('[data-assignment-results-title]').textContent = assignment.title;
    resultsDialog.querySelector('[data-assignment-results-subtitle]').textContent = `${assignment.display_name || assignment.username} · ${attempts.length} attempt${attempts.length === 1 ? '' : 's'} used of ${assignment.max_attempts}`;
    const body = resultsDialog.querySelector('[data-assignment-results-body]');
    body.replaceChildren();
    const scores = attempts.filter((attempt) => attempt.percentage !== null).map((attempt) => Number(attempt.percentage));
    const summary = document.createElement('div'); summary.className = 'attempt-history-summary';
    [[String(attempts.length), 'Attempts'], [scores.length ? `${Math.max(...scores).toFixed(2).replace(/\.00$/, '')}%` : '—', 'Best result'], [`${assignment.pass_mark_percent}%`, 'Pass mark']].forEach(([value, label]) => {
      const item = document.createElement('span');
      const strong = document.createElement('strong'); strong.textContent = value;
      const small = document.createElement('small'); small.textContent = label;
      item.append(strong, small); summary.append(item);
    });
    const list = document.createElement('div'); list.className = 'attempt-history-list';
    attempts.forEach((attempt) => {
      const card = document.createElement('article'); card.className = 'attempt-history-item';
      const header = document.createElement('header');
      const title = document.createElement('span');
      const strong = document.createElement('strong'); strong.textContent = `Attempt ${attempt.attempt_number}`;
      const small = document.createElement('small'); small.textContent = formatDateTime(attempt.submitted_at || attempt.started_at);
      title.append(strong, small);
      const outcome = document.createElement('span');
      outcome.className = `result-pill ${attempt.passed === true ? 'pass' : attempt.passed === false ? 'fail' : 'neutral'}`;
      outcome.textContent = attempt.percentage === null ? attempt.status.replaceAll('_', ' ') : `${Number(attempt.percentage).toFixed(2).replace(/\.00$/, '')}% · ${attempt.passed ? 'Passed' : 'Not passed'}`;
      header.append(title, outcome);
      const details = document.createElement('dl');
      const detailRows = [
        ['Finished', formatDateTime(attempt.submitted_at)],
        ['Duration', formatDuration(attempt.duration_seconds)],
        ['Integrity', `${attempt.integrity_status || 'clear'} · ${attempt.focus_violations} focus flag${attempt.focus_violations === 1 ? '' : 's'}`],
      ];
      detailRows.forEach(([label, value]) => { const row = document.createElement('div'); const dt = document.createElement('dt'); dt.textContent = label; const dd = document.createElement('dd'); dd.textContent = value; row.append(dt, dd); details.append(row); });
      card.append(header, details);
      const actions = document.createElement('footer'); actions.className = 'attempt-history-actions';
      if (attempt.percentage !== null) {
        const link = document.createElement('a'); link.className = 'tiny-link attempt-result-link'; link.href = hub.url(`/tests/result/${attempt.id}?from=admin`); link.textContent = 'Open full result →'; card.append(link);
        actions.append(link);
      }
      if (attempt.status !== 'in_progress') {
        const remove = document.createElement('button');
        remove.type = 'button'; remove.className = 'text-button danger-text attempt-delete-button'; remove.textContent = 'Delete this result';
        remove.addEventListener('click', async () => {
          const confirmed = await hub.confirm({
            title: `Delete attempt ${attempt.attempt_number}?`,
            message: `This permanently removes this result for “${assignment.title}”, including its answers, score and integrity events. The remaining attempts will be renumbered and one attempt slot becomes available again.`,
            confirmLabel: 'Delete result',
            danger: true,
          });
          if (!confirmed) return;
          setBusy(remove, true, 'Deleting…');
          try {
            await hub.api(`/api/admin/attempts/${attempt.id}`, { method: 'DELETE' });
            successReload('Test result deleted', 'The remaining results and attempt allowance have been updated.');
          } catch (error) { hub.toast('Could not delete result', error.message, 'error', 6000); setBusy(remove, false); }
        });
        actions.append(remove);
      }
      if (actions.childElementCount) card.append(actions);
      list.append(card);
    });
    body.append(summary, list);
    hub.showDialog(resultsDialog);
  }));
  resultsDialog?.querySelector('[data-clear-assignment-history]')?.addEventListener('click', async (event) => {
    const button = event.currentTarget;
    const attemptCount = Number(button.dataset.attemptCount) || 0;
    const confirmed = await hub.confirm({
      title: `Clear all ${button.dataset.assignmentName}'s results for this test?`,
      message: `This permanently deletes ${attemptCount} attempt${attemptCount === 1 ? '' : 's'} for “${button.dataset.testTitle}”, including answers, scores and integrity events. The assignment will be issued again with zero attempts; an expired due date will be removed. This cannot be undone.`,
      confirmLabel: 'Clear All Test Results',
      danger: true,
    });
    if (!confirmed) return;
    setBusy(button, true, 'Clearing history…');
    try {
      const response = await hub.api(`/api/admin/assignments/${button.dataset.assignmentId}/history/clear`, { method: 'POST', body: {} });
      successReload('Test history cleared', `${response.data.attempts_deleted} attempt${response.data.attempts_deleted === 1 ? '' : 's'} deleted. ${response.data.user_name} can begin again.`);
    } catch (error) {
      hub.toast('Could not clear test history', error.message, 'error', 6000);
      setBusy(button, false);
    }
  });

  const reviewDialog = document.querySelector('[data-leave-review-dialog]');
  const reviewForm = document.querySelector('[data-leave-review-form]');
  document.querySelectorAll('[data-review-leave]').forEach((button) => button.addEventListener('click', () => {
    const request = byId(leaveData.requests, button.dataset.reviewLeave);
    const decision = button.dataset.decision;
    reviewForm.reset(); reviewForm.elements.request_id.value = request.id; reviewForm.elements.decision.value = decision;
    const conditional = decision === 'conditional';
    reviewForm.querySelector('[data-leave-review-title]').textContent = decision === 'approved' ? 'Approve leave' : (conditional ? 'Approve with conditions' : 'Decline leave');
    const bookedHolidays = request.booked_bank_holidays?.length || 0;
    reviewForm.querySelector('[data-leave-review-summary]').textContent = `${request.display_name || request.username} · ${request.requested_days} leave day${request.requested_days === 1 ? '' : 's'} · ${request.date_summary} · ${request.leave_year} balance${bookedHolidays ? ` · ${bookedHolidays} Bank Holiday${bookedHolidays === 1 ? '' : 's'} booked` : ''}`;
    const showAdvance = request.next_year_days > 0 && decision !== 'declined';
    const advancePanel = reviewForm.querySelector('[data-leave-advance-review]');
    advancePanel.hidden = !showAdvance;
    reviewForm.elements.confirm_advance.disabled = !showAdvance;
    reviewForm.elements.confirm_advance.required = showAdvance;
    reviewForm.querySelector('[data-leave-review-allocation]').textContent = showAdvance
      ? `${formatDays(request.leave_year_days)} days from ${request.leave_year} and ${formatDays(request.next_year_days)} days from ${request.leave_year + 1}.`
      : '';
    const note = reviewForm.elements.note;
    note.required = conditional;
    note.placeholder = conditional ? 'Describe the conditions the requester must accept' : 'Shown to the user with the decision';
    reviewForm.querySelector('[data-leave-note-requirement]').textContent = conditional ? 'required' : 'optional';
    reviewForm.querySelector('[data-leave-condition-help]').hidden = !conditional;
    const submit = reviewForm.querySelector('[data-leave-decision-button]'); submit.textContent = decision === 'approved' ? 'Approve & update rota' : (conditional ? 'Send conditional approval' : 'Decline request'); submit.classList.toggle('danger-button', decision === 'declined');
    hub.showDialog(reviewDialog);
  }));
  reviewForm.addEventListener('submit', async (event) => {
    event.preventDefault(); const submit = reviewForm.querySelector('[type="submit"]'); setBusy(submit, true, 'Saving decision…');
    try {
      const decision = reviewForm.elements.decision.value;
      const requestId = reviewForm.elements.request_id.value;
      const pending = byId(leaveData.requests, requestId);
      const advanceToken = reviewForm.elements.confirm_advance.checked ? pending?.advance_token : null;
      const { request } = await hub.api(`/api/admin/leave/${requestId}/review`, {
        method: 'POST',
        body: { decision, note: reviewForm.elements.note.value, ...(advanceToken ? { advance_token: advanceToken } : {}) },
      });
      const allowance = request.next_year_days > 0 ? `${request.leave_year} and ${request.leave_year + 1} balances` : `${request.leave_year} balance`;
      const message = decision === 'approved'
        ? `The ${allowance} and any linked Rota dates were updated together.`
        : decision === 'conditional'
          ? `The days remain reserved against the ${allowance} until the requester accepts.`
          : 'The user has been notified.';
      successReload('Leave decision saved', message);
    }
    catch (error) { hub.toast('Could not review leave', error.message, 'error', 5500); setBusy(submit, false); }
  });
  document.querySelectorAll('[data-cancel-leave]').forEach((button) => button.addEventListener('click', async () => {
    if (!await hub.confirm({ title: 'Cancel approved leave?', message: 'The days will be returned to the allowances used and eligible Rota cells will restore their previous shifts.', confirmLabel: 'Cancel approval', danger: true })) return;
    try {
      const { request } = await hub.api(`/api/admin/leave/${button.dataset.cancelLeave}/cancel`, {
        method: 'POST',
        body: { note: 'Approved leave cancelled by ' + document.querySelector('.profile-chip strong')?.textContent },
      });
      const allowance = request.next_year_days > 0 ? `${request.leave_year} and ${request.leave_year + 1} balances` : `${request.leave_year} balance`;
      successReload('Approved leave cancelled', `The ${allowance} and eligible Rota cells were updated.`);
    }
    catch (error) { hub.toast('Could not cancel leave', error.message, 'error', 5500); }
  }));

  const balanceDialog = document.querySelector('[data-balance-dialog]');
  const balanceForm = document.querySelector('[data-balance-form]');
  if (balanceDialog && balanceForm) {
    const balanceModeButtons = [...balanceForm.querySelectorAll('[data-balance-mode]')];
    const adjustPanel = balanceForm.querySelector('[data-balance-adjust-panel]');
    const schedulePanel = balanceForm.querySelector('[data-balance-schedule-panel]');
    const scheduleCurrent = balanceForm.querySelector('[data-balance-schedule-current]');
    const scheduleSummary = balanceForm.querySelector('[data-balance-schedule-summary]');
    const noteInput = balanceForm.elements.note;
    const noteLabel = balanceForm.querySelector('[data-balance-note-label]');
    const description = balanceForm.querySelector('[data-balance-description]');
    const submit = balanceForm.querySelector('[data-balance-submit]');
    let balanceMode = 'adjust';
    let balanceModeNotes = { adjust: '', schedule: '' };

    const defaultReplenishmentDate = () => {
      const nextYear = Math.max(new Date().getFullYear(), Number(leaveData.year) || 0) + 1;
      return `${nextYear}-01-01T00:00`;
    };
    const scheduleDescription = (schedule) => {
      const amount = Number(schedule.allowance_days).toFixed(2).replace(/\.00$/, '').replace(/(\.\d)0$/, '$1');
      const options = [];
      if (schedule.carry_over) options.push('unused days carry over');
      if (schedule.recurring_annually) options.push('repeats annually');
      return `${amount} days · ${schedule.run_at_label}${options.length ? ` · ${options.join(' · ')}` : ''}`;
    };
    const setBalanceMode = (mode, preserveNote = true) => {
      if (preserveNote) balanceModeNotes[balanceMode] = noteInput.value;
      balanceMode = mode === 'schedule' ? 'schedule' : 'adjust';
      balanceForm.elements.mode.value = balanceMode;
      const scheduling = balanceMode === 'schedule';
      adjustPanel.hidden = scheduling;
      schedulePanel.hidden = !scheduling;
      balanceForm.elements.delta.disabled = scheduling;
      balanceForm.elements.delta.required = !scheduling;
      balanceForm.elements.allowance_days.disabled = !scheduling;
      balanceForm.elements.allowance_days.required = scheduling;
      balanceForm.elements.run_at.disabled = !scheduling;
      balanceForm.elements.run_at.required = scheduling;
      balanceForm.elements.carry_over.disabled = !scheduling;
      balanceForm.elements.recurring_annually.disabled = !scheduling;
      balanceModeButtons.forEach((button) => {
        const active = button.dataset.balanceMode === balanceMode;
        button.classList.toggle('active', active);
        button.setAttribute('aria-pressed', String(active));
      });
      noteInput.value = balanceModeNotes[balanceMode] || '';
      noteInput.placeholder = scheduling ? 'Why or when this allowance renews' : 'Why this balance is changing';
      noteLabel.firstChild.textContent = scheduling ? 'Schedule note ' : 'Reason ';
      description.textContent = scheduling
        ? 'Choose the exact UK date and time for this person’s next leave allowance.'
        : `Add or remove days from this person’s ${leaveData.year} leave balance.`;
      submit.textContent = scheduling ? 'Save replenishment' : 'Apply adjustment';
    };

    balanceModeButtons.forEach((button) => button.addEventListener('click', () => setBalanceMode(button.dataset.balanceMode)));
    document.querySelectorAll('[data-adjust-balance]').forEach((button) => button.addEventListener('click', () => {
      const balance = byId(leaveData.balances, button.dataset.adjustBalance);
      if (!balance) return;
      const schedule = balance.replenishment;
      balanceForm.reset();
      balanceForm.elements.user_id.value = balance.id;
      balanceForm.elements.year.value = leaveData.year;
      balanceForm.elements.current.value = `${balance.remaining_days} days`;
      balanceForm.elements.allowance_days.value = schedule?.allowance_days ?? balance.allowance_days ?? 28;
      balanceForm.elements.run_at.value = schedule?.run_at || defaultReplenishmentDate();
      balanceForm.elements.carry_over.checked = Boolean(schedule?.carry_over);
      balanceForm.elements.recurring_annually.checked = Boolean(schedule?.recurring_annually);
      balanceModeNotes = { adjust: '', schedule: schedule?.note || '' };
      balanceForm.querySelector('[data-balance-title]').textContent = `Adjust ${balance.display_name || balance.username} · ${leaveData.year}`;
      scheduleCurrent.hidden = !schedule;
      if (schedule) scheduleSummary.textContent = scheduleDescription(schedule);
      setBalanceMode('adjust', false);
      hub.showDialog(balanceDialog);
    }));
    balanceForm.addEventListener('submit', async (event) => {
      event.preventDefault();
      const submittedMode = balanceMode;
      setBusy(submit, true, submittedMode === 'schedule' ? 'Scheduling…' : 'Applying…');
      try {
        if (submittedMode === 'schedule') {
          await hub.api('/api/admin/leave/balances/replenishment', {
            method: 'POST',
            body: {
              user_id: Number(balanceForm.elements.user_id.value),
              allowance_days: Number(balanceForm.elements.allowance_days.value),
              run_at: balanceForm.elements.run_at.value,
              carry_over: balanceForm.elements.carry_over.checked,
              recurring_annually: balanceForm.elements.recurring_annually.checked,
              note: balanceForm.elements.note.value,
            },
          });
          successReload('Replenishment scheduled', 'The allowance will update automatically at the chosen UK date and time.');
        } else {
          await hub.api('/api/admin/leave/balances/adjust', {
            method: 'POST',
            body: {
              user_id: Number(balanceForm.elements.user_id.value),
              year: Number(balanceForm.elements.year.value),
              delta: Number(balanceForm.elements.delta.value),
              note: balanceForm.elements.note.value,
            },
          });
          successReload('Balance adjusted', 'The audit trail and user notification were created.');
        }
      } catch (error) {
        hub.toast(submittedMode === 'schedule' ? 'Could not schedule replenishment' : 'Could not adjust balance', error.message, 'error', 5500);
        setBusy(submit, false);
      }
    });
    balanceForm.querySelector('[data-cancel-balance-schedule]')?.addEventListener('click', async (event) => {
      const button = event.currentTarget;
      const confirmed = await hub.confirm({
        title: 'Cancel this replenishment?',
        message: 'The future allowance change will be removed. The person’s current balance is not affected.',
        confirmLabel: 'Cancel schedule',
        danger: true,
      });
      if (!confirmed) return;
      setBusy(button, true, 'Cancelling…');
      try {
        await hub.api('/api/admin/leave/balances/replenishment/cancel', {
          method: 'POST',
          body: { user_id: Number(balanceForm.elements.user_id.value) },
        });
        successReload('Replenishment cancelled', 'The current leave balance was left unchanged.');
      } catch (error) {
        hub.toast('Could not cancel replenishment', error.message, 'error', 5500);
        setBusy(button, false);
      }
    });
  }
  document.querySelector('[data-replenish-leave]')?.addEventListener('click', async () => {
    if (!await hub.confirm({ title: `Replenish every active account for ${leaveData.year}?`, message: 'This sets each annual allowance to 28 days, clears adjustments and resets ordinary usage. Approved advance leave and pending reservations still count against the allowance.', confirmLabel: 'Replenish to 28 days', danger: true })) return;
    try { const response = await hub.api('/api/admin/leave/replenish', { method: 'POST', body: { year: leaveData.year } }); successReload('Balances replenished', `${response.updated} active account${response.updated === 1 ? '' : 's'} replenished.`); }
    catch (error) { hub.toast('Could not replenish balances', error.message, 'error', 5500); }
  });

  const formatDays = (value, signed = false) => {
    const number = Number(value) || 0;
    const formatted = number.toFixed(2).replace(/\.00$/, '').replace(/(\.\d)0$/, '$1');
    return `${signed && number > 0 ? '+' : ''}${formatted}`;
  };
  const balanceHistoryDialog = document.querySelector('[data-balance-history-dialog]');
  if (balanceHistoryDialog) {
    const yearSelect = balanceHistoryDialog.querySelector('[data-balance-history-year-select]');
    const historyTitle = balanceHistoryDialog.querySelector('[data-balance-history-title]');
    const historySubtitle = balanceHistoryDialog.querySelector('[data-balance-history-subtitle]');
    const historyBody = balanceHistoryDialog.querySelector('[data-balance-history-body]');
    let historyAccount;
    let historyRequest;

    const loadBalanceHistory = async () => {
      historyRequest?.abort();
      historyRequest = new AbortController();
      const { signal } = historyRequest;
      const year = Number(yearSelect.value);
      historyTitle.textContent = `${historyAccount.name} · ${year}`;
      historySubtitle.textContent = '';
      const loading = document.createElement('div');
      loading.className = 'dialog-loading';
      loading.setAttribute('role', 'status');
      loading.textContent = 'Loading balance history…';
      historyBody.replaceChildren(loading);
      historyBody.setAttribute('aria-busy', 'true');
      try {
        const { data } = await hub.api(`/api/admin/leave/balances/${historyAccount.id}/history?year=${year}`, { signal });
        if (signal.aborted || !balanceHistoryDialog.open) return;
        historyBody.replaceChildren();
        historySubtitle.textContent = data.balance
          ? `${formatDays(data.balance.remaining_days)} days remaining · ${formatDays(data.balance.available_days)} available`
          : `No entitlement recorded for ${year}.`;
        if (data.history.length === 0) {
          const empty = document.createElement('div');
          empty.className = 'balance-history-empty';
          empty.textContent = `No balance changes recorded for ${year}.`;
          historyBody.append(empty);
          return;
        }
        const list = document.createElement('div');
        list.className = 'balance-history-list';
        data.history.forEach((entry) => {
          const item = document.createElement('article'); item.className = 'balance-history-item';
          const marker = document.createElement('i'); marker.className = Number(entry.amount_days) < 0 ? 'negative' : Number(entry.amount_days) > 0 ? 'positive' : 'neutral';
          const content = document.createElement('div');
          const header = document.createElement('header');
          const title = document.createElement('span'); const strong = document.createElement('strong'); strong.textContent = entry.action_label; const small = document.createElement('small'); small.textContent = formatDateTime(entry.created_at); title.append(strong, small);
          const amount = document.createElement('b'); amount.className = Number(entry.amount_days) < 0 ? 'negative' : 'positive'; amount.textContent = `${formatDays(entry.amount_days, true)} days`;
          header.append(title, amount);
          const movement = document.createElement('div'); movement.className = 'balance-history-movement';
          [['Before', `${formatDays(entry.balance_before)} days`], ['After', `${formatDays(entry.balance_after)} days`], ['Changed by', entry.actor_name || 'System']].forEach(([label, value]) => { const part = document.createElement('span'); const em = document.createElement('small'); em.textContent = label; const valueNode = document.createElement('strong'); valueNode.textContent = value; part.append(em, valueNode); movement.append(part); });
          content.append(header, movement);
          if (entry.note) { const note = document.createElement('p'); note.textContent = entry.note; content.append(note); }
          if (entry.leave_request_id) { const request = document.createElement('small'); request.className = 'balance-history-request'; request.textContent = `Leave request #${entry.leave_request_id}`; content.append(request); }
          item.append(marker, content); list.append(item);
        });
        historyBody.append(list);
      } catch (error) {
        if (signal.aborted || !balanceHistoryDialog.open) return;
        historySubtitle.textContent = 'History could not be loaded.';
        const failure = document.createElement('div');
        failure.className = 'balance-history-empty error';
        failure.textContent = error.message;
        historyBody.replaceChildren(failure);
      } finally {
        if (!signal.aborted) historyBody.removeAttribute('aria-busy');
      }
    };

    document.querySelectorAll('[data-balance-history]').forEach((button) => button.addEventListener('click', () => {
      historyAccount = { id: Number(button.dataset.balanceHistory), name: button.dataset.balanceHistoryName };
      yearSelect.value = button.dataset.balanceHistoryYear || String(leaveData.year);
      loadBalanceHistory();
      hub.showDialog(balanceHistoryDialog);
    }));
    yearSelect.addEventListener('change', loadBalanceHistory);
    balanceHistoryDialog.addEventListener('close', () => {
      if (!balanceHistoryDialog.open) historyRequest?.abort();
    });
  }

  const powerDialog = document.querySelector('[data-power-dialog]');
  const powerForm = document.querySelector('[data-power-form]');
  if (permissionData && powerDialog && powerForm) {
    const updatePowerCount = () => {
      const count = powerForm.querySelectorAll('[data-power-choice]:checked:not(:disabled)').length
        + [...powerForm.querySelectorAll('[data-power-level]:not(:disabled)')].filter(select => select.value).length;
      const isUser = powerForm.elements.subject_type.value === 'user';
      powerForm.querySelector('[data-power-selection-count]').textContent = `${count} ${isUser ? 'effective' : 'extra'} power${count === 1 ? '' : 's'} selected`;
    };
    const openPowerEditor = (type, id) => {
      const record = type === 'position'
        ? permissionData.positions.find((item) => item.name === id)
        : byId(permissionData.users, id);
      if (!record) return;
      const inherited = new Set(type === 'position' ? record.baseline : record.position_effective);
      const grants = new Set(record.grants || []);
      const denials = new Set(record.denials || []);
      const effective = new Set(record.effective || []);
      const name = type === 'position' ? record.name : (record.display_name || record.username);
      powerForm.reset(); powerForm.elements.subject_type.value = type; powerForm.elements.subject_id.value = type === 'position' ? record.name : record.id;
      powerForm.querySelector('[data-power-dialog-title]').textContent = `Powers for ${name}`;
      powerForm.querySelector('[data-power-dialog-subtitle]').textContent = type === 'position'
        ? `These extra powers will apply to everyone whose position is ${record.name}.`
        : record.position === 'Administrator'
          ? `${name}'s Administrator powers stay protected. Assign or remove their individual Site Administrator access here.`
          : `${name} inherits powers from ${record.position}; every switch here controls this account’s effective access.`;
      const options = powerForm.querySelector('[data-power-options]');
      options.replaceChildren();
      const legend = document.createElement('legend'); legend.textContent = 'Available Powers'; options.append(legend);
      permissionData.capabilities.forEach((capability) => {
        const inheritedPower = inherited.has(capability.key);
        const locked = type === 'position' ? inheritedPower || capability.individual_only
          : record.position === 'Administrator' && !capability.individual_only;
        if (capability.levels?.length) {
          const label = document.createElement('label');
          label.className = 'power-option power-level-option' + (locked ? ' inherited' : '');
          const copy = document.createElement('span');
          const title = document.createElement('strong');
          title.textContent = capability.label;
          const hint = document.createElement('small');
          copy.append(title, hint);
          const select = document.createElement('select');
          select.dataset.powerLevel = capability.key;
          select.setAttribute('aria-label', capability.label);
          select.disabled = locked;
          select.append(new Option('Default', ''), ...capability.levels.map(level => new Option(level.label, level.key)));
          const selected = capability.levels.find(level => level.key.startsWith('off_') && effective.has(level.key))
            ?? [...capability.levels].reverse().find(level => effective.has(level.key));
          select.value = selected?.key ?? '';
          const describe = () => {
            const level = capability.levels.find(item => item.key === select.value);
            hint.textContent = level?.description || 'Uses ordinary access for this position.';
          };
          select.addEventListener('change', () => { describe(); updatePowerCount(); });
          describe();
          label.append(copy, select);
          options.append(label);
          return;
        }
        const denied = type === 'user' && denials.has(capability.key);
        const label = document.createElement('label'); label.className = `power-option${locked ? ' inherited' : ''}${denied ? ' denied' : ''}`;
        const input = document.createElement('input'); input.type = 'checkbox'; input.value = capability.key; input.dataset.powerChoice = ''; input.checked = type === 'user' ? effective.has(capability.key) : (inheritedPower || grants.has(capability.key)); input.disabled = Boolean(locked);
        const marker = document.createElement('span'); marker.className = 'power-check'; marker.textContent = '✓';
        const copy = document.createElement('span'); const strong = document.createElement('strong'); strong.textContent = capability.label;
        const small = document.createElement('small'); small.textContent = capability.description;
        const source = document.createElement('em'); source.textContent = locked ? (capability.individual_only ? 'Individual accounts only' : 'Built in') : (denied ? 'Inherited · switched off' : (inheritedPower ? `Inherited from ${record.position}` : (grants.has(capability.key) ? 'Extra grant' : capability.area)));
        copy.append(strong, small); label.append(input, marker, copy, source); options.append(label);
        input.addEventListener('change', () => {
          const isDenied = type === 'user' && inheritedPower && !input.checked;
          label.classList.toggle('denied', isDenied);
          source.textContent = isDenied ? 'Inherited · switched off' : (inheritedPower ? `Inherited from ${record.position}` : (input.checked ? 'Extra grant' : capability.area));
          updatePowerCount();
        });
      });
      updatePowerCount(); hub.showDialog(powerDialog);
    };
    document.querySelectorAll('[data-edit-power]').forEach((button) => button.addEventListener('click', () => openPowerEditor(button.dataset.powerType, button.dataset.powerId)));
    powerForm.addEventListener('submit', async (event) => {
      event.preventDefault();
      const type = powerForm.elements.subject_type.value;
      const id = powerForm.elements.subject_id.value;
      const capabilities = [...powerForm.querySelectorAll('[data-power-choice]:checked:not(:disabled)')].map((input) => input.value);
      capabilities.push(...[...powerForm.querySelectorAll('[data-power-level]:not(:disabled)')].map(select => select.value).filter(Boolean));
      const submit = powerForm.querySelector('[type="submit"]'); setBusy(submit, true);
      try {
        const endpoint = type === 'position' ? '/api/admin/permissions/position' : `/api/admin/permissions/users/${id}`;
        const body = type === 'position' ? { position: id, capabilities } : { capabilities };
        await hub.api(endpoint, { method: 'POST', body });
        successReload('Powers updated', type === 'position' ? 'Everyone in that position will receive the updated access.' : 'The individual grants and inherited-power overrides have been updated.');
      } catch (error) { hub.toast('Could not update powers', error.message, 'error', 5500); setBusy(submit, false); }
    });
  }

  const attachSearch = (selector, rowSelector) => document.querySelector(selector)?.addEventListener('input', (event) => {
    const query = event.target.value.trim().toLowerCase();
    document.querySelectorAll(rowSelector).forEach((row) => { row.hidden = query !== '' && !(row.dataset.search || '').includes(query); });
  });
  const questionSearch = document.querySelector('[data-question-search]');
  const questionCategoryFilter = document.querySelector('[data-question-category-filter]');
  const questionTestFilter = document.querySelector('[data-question-test-filter]');
  const questionStatusFilter = document.querySelector('[data-question-status-filter]');
  const questionTypeFilter = document.querySelector('[data-question-type-filter]');
  const questionSort = document.querySelector('[data-question-sort]');
  const questionPageSize = document.querySelector('[data-question-page-size]');
  const questionGroups = [...document.querySelectorAll('[data-question-group]')];
  const questionBranchHeaders = [...document.querySelectorAll('[data-question-branch]')];
  const questionRows = [...document.querySelectorAll('[data-question-row]')];
  const questionPanel = document.querySelector('.question-bank-panel');
  const questionSummary = document.querySelector('[data-question-results-summary]');
  const questionPager = document.querySelector('[data-question-pager]');
  const questionPageLabel = document.querySelector('[data-question-page-label]');
  const questionPagePrevious = document.querySelector('[data-question-page-previous]');
  const questionPageNext = document.querySelector('[data-question-page-next]');
  const questionCategoryIndex = document.querySelector('[data-question-category-index]');
  const questionBrowserBody = questionCategoryIndex?.querySelector('[data-question-browser-body]');
  const questionBrowserSearch = questionCategoryIndex?.querySelector('[data-question-browser-search]');
  const questionBrowserList = questionCategoryIndex?.querySelector('[data-question-browser-list]');
  const questionBrowserDisclosure = questionCategoryIndex && questionBrowserBody
    ? hub.createDisclosure(questionCategoryIndex, { body: questionBrowserBody }) : null;
  const questionCategoryManager = document.querySelector('[data-question-category-manager]');
  const questionCategoryManagerToggle = questionCategoryManager?.querySelector('[data-question-category-manager-toggle]');
  const questionCategoryManagerBody = questionCategoryManager?.querySelector('[data-question-category-manager-body]');
  const questionCategoryTree = questionCategoryManager?.querySelector('[data-question-category-tree]');
  const questionCategoryList = document.querySelector('.question-category-list');
  let questionPage = 1;
  const questionExpandedStorageKey = 'erc-question-bank-expanded-categories';
  const questionCollapsedParentsKey = 'erc-question-bank-collapsed-parents';
  let questionExpandedCategories = new Set();
  let questionCollapsedParents = new Set();
  try {
    const storedQuestionCategories = JSON.parse(window.sessionStorage.getItem(questionExpandedStorageKey) || '[]');
    if (Array.isArray(storedQuestionCategories)) questionExpandedCategories = new Set(storedQuestionCategories.map(String));
    const storedQuestionParents = JSON.parse(window.sessionStorage.getItem(questionCollapsedParentsKey) || '[]');
    if (Array.isArray(storedQuestionParents)) questionCollapsedParents = new Set(storedQuestionParents.map(String));
  } catch { /* A fresh session simply starts with every category collapsed. */ }
  const saveQuestionExpandedCategories = () => {
    try { window.sessionStorage.setItem(questionExpandedStorageKey, JSON.stringify([...questionExpandedCategories])); } catch { /* Session storage can be unavailable. */ }
  };
  const saveQuestionCollapsedParents = () => {
    try { window.sessionStorage.setItem(questionCollapsedParentsKey, JSON.stringify([...questionCollapsedParents])); } catch { /* Session storage can be unavailable. */ }
  };
  questionCategoryList?.addEventListener('click', (event) => {
    const toggle = event.target.closest('[data-question-parent-toggle]');
    const dragHandle = event.target.closest('[data-question-category-list-drag]');
    if (!toggle && !dragHandle) return;
    event.preventDefault();
    event.stopPropagation();
    if (!toggle) return;
    const id = String(toggle.dataset.questionParentToggle);
    if (questionCollapsedParents.has(id)) questionCollapsedParents.delete(id); else questionCollapsedParents.add(id);
    saveQuestionCollapsedParents();
    filterQuestions();
  });
  questionGroups.forEach((group) => {
    group.open = questionExpandedCategories.has(group.dataset.categoryId || '');
    group.addEventListener('toggle', () => {
      const category = group.dataset.categoryId || '';
      if (group.open) questionExpandedCategories.add(category); else questionExpandedCategories.delete(category);
      saveQuestionExpandedCategories();
    });
  });

  const questionCategoryOptionLabel = (category) => `${'— '.repeat(Math.min(8, Number(category.depth) || 0))}${category.name}`;

  function renderQuestionCategoryOptions() {
    const selectedQuestionCategory = questionCategoryChoice?.value || String(defaultQuestionCategoryId());
    if (questionCategoryChoice) {
      questionCategoryChoice.replaceChildren();
      questionCategoriesData().forEach((category) => questionCategoryChoice.add(new Option(questionCategoryOptionLabel(category), String(category.id))));
      questionCategoryChoice.add(new Option('+ New top-level category…', '__new__'));
      questionCategoryChoice.value = [...questionCategoryChoice.options].some((option) => option.value === selectedQuestionCategory)
        ? selectedQuestionCategory
        : String(defaultQuestionCategoryId());
      updateQuestionCategoryField();
    }
    if (questionCategoryFilter) {
      const selectedFilter = questionCategoryFilter.value;
      questionCategoryFilter.replaceChildren(new Option('All categories', ''));
      questionCategoriesData().forEach((category) => questionCategoryFilter.add(new Option(questionCategoryOptionLabel(category), String(category.id))));
      questionCategoryFilter.value = [...questionCategoryFilter.options].some((option) => option.value === selectedFilter) ? selectedFilter : '';
    }
  }

  function renderQuestionCategoryIndex() {
    if (!questionBrowserList) return;
    const activeCategory = questionCategoryFilter?.value || '';
    questionBrowserList.replaceChildren();
    const mark = questionCategoryIndex.querySelector('[data-question-browser-mark]');
    if (mark && !mark.firstChild) mark.append(createQuestionCategoryGlyph());
    const all = questionCategoryIndex.querySelector('[data-question-category-jump=""]');
    if (all) all.querySelector('b').textContent = String(testData.questions.length);
    const groups = new Map();
    questionCategoriesData().forEach((category) => {
      const root = questionCategoryRoot(category.id) || category;
      const rootId = String(root.id);
      let group = groups.get(rootId);
      if (!group) {
        group = document.createElement('section');
        group.className = 'question-category-browser-group';
        group.dataset.questionBrowserGroup = rootId;
        group.dataset.categoryTone = String(questionCategoryTone(root.id));
        group.setAttribute('aria-label', root.name);
        groups.set(rootId, group);
        questionBrowserList.append(group);
      }
      const button = document.createElement('button');
      const categoryId = String(category.id);
      button.type = 'button';
      button.className = 'question-category-index-button';
      button.dataset.questionCategoryJump = categoryId;
      button.dataset.categoryTone = String(questionCategoryTone(category.id));
      button.dataset.categoryDepth = String(category.depth || 0);
      button.style.setProperty('--question-browser-indent', `${Math.min(3, Math.max(0, Number(category.depth) || 0)) * 12}px`);
      button.title = `Show ${category.path || category.name} questions`;
      button.classList.toggle('is-active', categoryId === activeCategory);
      button.setAttribute('aria-pressed', categoryId === activeCategory ? 'true' : 'false');
      const name = document.createElement('span');
      name.className = 'question-category-browser-name';
      name.textContent = category.name;
      const count = document.createElement('b');
      count.textContent = String(Number(category.total_question_count || 0));
      button.append(createQuestionCategoryGlyph(), name, count);
      if (categoryId === rootId) group.prepend(button);
      else {
        let children = group.querySelector('.question-category-browser-children');
        if (!children) {
          children = document.createElement('div');
          children.className = 'question-category-browser-children';
          group.append(children);
        }
        children.append(button);
      }
    });
    filterQuestionCategoryBrowser();
    syncQuestionCategoryBrowser();
  }

  function syncQuestionCategoryBrowser() {
    if (!questionCategoryIndex) return;
    const category = questionCategoryById(questionCategoryFilter?.value);
    const path = category ? category.path || category.name : 'All categories';
    const current = questionCategoryIndex.querySelector('[data-question-browser-current]');
    const count = questionCategoryIndex.querySelector('[data-question-browser-count]');
    if (current) { current.textContent = path; current.title = path; }
    if (count) {
      const total = category ? Number(category.total_question_count || 0) : testData.questions.length;
      count.textContent = `${total} question${total === 1 ? '' : 's'}`;
    }
    if (category) questionCategoryIndex.dataset.categoryTone = String(questionCategoryTone(category.id));
    else delete questionCategoryIndex.dataset.categoryTone;
  }

  function filterQuestionCategoryBrowser() {
    if (!questionBrowserList) return;
    const query = questionBrowserSearch?.value.trim().toLocaleLowerCase() || '';
    const visible = new Set();
    let matches = 0;
    questionCategoriesData().forEach((category) => {
      if (query && !`${category.name} ${category.path || ''}`.toLocaleLowerCase().includes(query)) return;
      matches++;
      let item = category;
      while (item && !visible.has(Number(item.id))) {
        visible.add(Number(item.id));
        item = item.parent_id === null ? null : questionCategoryById(item.parent_id);
      }
    });
    questionBrowserList.querySelectorAll('[data-question-category-jump]').forEach((button) => {
      button.hidden = !visible.has(Number(button.dataset.questionCategoryJump));
    });
    questionBrowserList.querySelectorAll('[data-question-browser-group]').forEach((group) => {
      group.hidden = !group.querySelector('[data-question-category-jump]:not([hidden])');
    });
    const empty = questionCategoryIndex.querySelector('[data-question-browser-empty]');
    if (empty) empty.hidden = matches !== 0;
    const results = questionCategoryIndex.querySelector('[data-question-browser-results]');
    if (results) results.textContent = query
      ? `${matches} matching categor${matches === 1 ? 'y' : 'ies'}`
      : `${questionCategoriesData().length} categor${questionCategoriesData().length === 1 ? 'y' : 'ies'}`;
  }

  function synchroniseQuestionCategoryPresentation({ rerenderTree = true, refilter = true } = {}) {
    const categoryMap = new Map(questionCategoriesData().map((category) => [Number(category.id), category]));
    testData.questions.forEach((question) => {
      const category = categoryMap.get(Number(question.category_id));
      if (!category) return;
      question.category = category.name;
      question.category_path = category.path || category.name;
    });
    questionRows.forEach((row) => {
      const category = categoryMap.get(Number(row.dataset.categoryId));
      const question = byId(testData.questions, row.dataset.questionId);
      if (!category || !question) return;
      row.dataset.search = `${question.question_text} ${category.path || category.name} ${question.tags || ''} ${question.question_type || ''}`.toLowerCase();
    });
    [...questionGroups, ...questionBranchHeaders].forEach((group) => {
      const category = categoryMap.get(Number(group.dataset.categoryId));
      if (!category) return;
      group.dataset.categoryTone = String(questionCategoryTone(category.id));
      group.dataset.categoryDepth = String(category.depth || 0);
      group.style.setProperty('--question-category-indent', `${Math.min(8, Number(category.depth) || 0) * 28}px`);
      const name = group.querySelector('[data-question-category-name]');
      const context = group.querySelector('[data-question-category-context]');
      const level = group.querySelector('[data-question-category-level]');
      if (name) name.textContent = category.name;
      if (context) context.textContent = Number(category.depth) > 0
        ? `Inside ${categoryMap.get(Number(category.parent_id))?.path || 'parent category'}`
        : 'Top-level category';
      if (level) level.textContent = `Level ${Number(category.depth || 0) + 1}`;
      if (group.matches('details')) {
        const summaryEnd = group.querySelector('.question-category-summary-end');
        const existingToggle = summaryEnd?.querySelector('[data-question-parent-toggle]');
        const hasChildren = questionCategoriesData().some((item) => Number(item.parent_id) === Number(category.id));
        if (hasChildren && summaryEnd && !existingToggle) {
          const toggle = document.createElement('button');
          toggle.className = 'question-parent-toggle';
          toggle.type = 'button';
          toggle.dataset.questionParentToggle = String(category.id);
          toggle.innerHTML = '<span class="ui-chevron" aria-hidden="true"></span>';
          summaryEnd.insertBefore(toggle, summaryEnd.querySelector('.disclosure-chevron'));
        } else if (!hasChildren && existingToggle) {
          existingToggle.remove();
          questionCollapsedParents.delete(String(category.id));
        }
      }
    });
    if (questionCategoryList) {
      questionCategoriesData().forEach((category) => {
        const branch = questionBranchHeaders.find((candidate) => Number(candidate.dataset.categoryId) === Number(category.id));
        const group = questionGroups.find((candidate) => Number(candidate.dataset.categoryId) === Number(category.id));
        if (branch) questionCategoryList.append(branch);
        if (group) questionCategoryList.append(group);
      });
    }
    renderQuestionCategoryOptions();
    renderQuestionCategoryIndex();
    if (rerenderTree) renderQuestionCategoryTree();
    if (refilter) filterQuestions(true);
  }

  let draggedQuestionCategoryId = null;
  let activeQuestionCategoryDrop = null;
  function clearQuestionCategoryDropState() {
    questionCategoryTree?.querySelectorAll('[data-category-drop-position]').forEach((row) => row.removeAttribute('data-category-drop-position'));
    questionCategoryList?.querySelectorAll('[data-category-drop-position]').forEach((row) => row.removeAttribute('data-category-drop-position'));
    questionCategoryTree?.querySelector('[data-question-category-root-drop]')?.classList.remove('is-active');
    activeQuestionCategoryDrop = null;
  }

  function bindQuestionPointerDrag(handle, { start, move, end, cancel }) {
    handle.addEventListener('pointerdown', (event) => {
      if (event.button !== 0 || !event.isPrimary) return;
      const pointerId = event.pointerId;
      const originX = event.clientX;
      const originY = event.clientY;
      let active = false;
      const cleanup = () => {
        window.removeEventListener('pointermove', onMove);
        window.removeEventListener('pointerup', onUp);
        window.removeEventListener('pointercancel', onCancel);
        if (handle.hasPointerCapture?.(pointerId)) handle.releasePointerCapture(pointerId);
      };
      const onMove = (nextEvent) => {
        if (nextEvent.pointerId !== pointerId) return;
        if (!active) {
          if (Math.hypot(nextEvent.clientX - originX, nextEvent.clientY - originY) < 6) return;
          if (start(nextEvent) === false) { cleanup(); cancel?.(); return; }
          active = true;
        }
        nextEvent.preventDefault();
        move(nextEvent);
      };
      const onUp = (nextEvent) => {
        if (nextEvent.pointerId !== pointerId) return;
        cleanup();
        if (!active) return;
        nextEvent.preventDefault();
        move(nextEvent);
        end(nextEvent);
      };
      const onCancel = (nextEvent) => {
        if (nextEvent.pointerId !== pointerId) return;
        cleanup();
        if (active) cancel?.();
      };
      event.preventDefault();
      handle.setPointerCapture?.(pointerId);
      window.addEventListener('pointermove', onMove, { passive: false });
      window.addEventListener('pointerup', onUp);
      window.addEventListener('pointercancel', onCancel);
    });
  }

  function questionCategoryDropAtPoint(event, sourceId, surface) {
    clearQuestionCategoryDropState();
    const hit = document.elementFromPoint(event.clientX, event.clientY);
    if (surface === 'tree') {
      const rootDrop = hit?.closest('[data-question-category-root-drop]');
      if (rootDrop && questionCategoryById(sourceId)?.parent_id !== null) {
        rootDrop.classList.add('is-active');
        activeQuestionCategoryDrop = { targetId: null, position: 'root-end' };
        return;
      }
    }
    const target = surface === 'tree'
      ? hit?.closest('[data-question-category-drop-target]')
      : hit?.closest('[data-question-group] > summary, [data-question-branch]');
    if (!target) return;
    const targetNode = surface === 'tree' ? target.closest('[data-question-category-node]') : target.closest('[data-question-group], [data-question-branch]');
    const targetId = Number(targetNode?.dataset.categoryId || targetNode?.dataset.questionCategoryNode);
    if (!targetId || targetId === sourceId) return;
    const targetCategory = questionCategoryById(targetId);
    if (!targetCategory) return;
    const bounds = target.getBoundingClientRect();
    const ratio = (event.clientY - bounds.top) / Math.max(1, bounds.height);
    const wantsNest = event.clientX >= bounds.left + Math.min(220, bounds.width * .3);
    const position = wantsNest && ratio >= .38 && ratio <= .62 ? 'inside' : (ratio < .5 ? 'before' : 'after');
    const descendants = questionCategoryDescendants(sourceId);
    const nextParent = position === 'inside' ? targetId : targetCategory.parent_id;
    if (descendants.has(targetId) || (nextParent !== null && descendants.has(Number(nextParent)))) return;
    target.dataset.categoryDropPosition = position;
    activeQuestionCategoryDrop = { targetId, position };
  }

  function orderedQuestionCategoriesAfterMove(draggedId, targetId, position) {
    const records = questionCategoriesData().map((category) => ({ ...category }));
    const recordById = new Map(records.map((category) => [Number(category.id), category]));
    const dragged = recordById.get(Number(draggedId));
    const target = targetId === null ? null : recordById.get(Number(targetId));
    if (!dragged || (targetId !== null && !target)) return null;
    const descendants = questionCategoryDescendants(draggedId);
    const nextParentId = position === 'inside' ? Number(targetId) : (position === 'root-end' ? null : target.parent_id);
    if (nextParentId !== null && descendants.has(Number(nextParentId))) return null;

    const keyFor = (parentId) => parentId === null ? 'root' : String(parentId);
    const children = new Map();
    records.forEach((category) => {
      const key = keyFor(category.parent_id);
      if (!children.has(key)) children.set(key, []);
      children.get(key).push(Number(category.id));
    });
    const previousSiblings = children.get(keyFor(dragged.parent_id)) || [];
    children.set(keyFor(dragged.parent_id), previousSiblings.filter((id) => id !== Number(draggedId)));
    dragged.parent_id = nextParentId;
    const nextKey = keyFor(nextParentId);
    const nextSiblings = children.get(nextKey) || [];
    if (position === 'root-end' || position === 'inside') {
      nextSiblings.push(Number(draggedId));
    } else {
      const targetIndex = nextSiblings.indexOf(Number(targetId));
      if (targetIndex < 0) return null;
      nextSiblings.splice(targetIndex + (position === 'after' ? 1 : 0), 0, Number(draggedId));
    }
    children.set(nextKey, nextSiblings);

    const ordered = [];
    const visit = (id) => {
      const record = recordById.get(Number(id));
      if (!record) return;
      ordered.push(record);
      (children.get(String(id)) || []).forEach(visit);
    };
    (children.get('root') || []).forEach(visit);
    return ordered.length === records.length ? ordered : null;
  }

  async function saveQuestionCategoryMove(draggedId, targetId, position) {
    const ordered = orderedQuestionCategoriesAfterMove(draggedId, targetId, position);
    if (!ordered) {
      hub.toast('Category was not moved', 'A category cannot be placed inside its own branch.', 'error', 4500);
      return;
    }
    questionCategoryManager?.classList.add('is-saving');
    questionCategoryList?.classList.add('is-saving');
    try {
      const response = await hub.api('/api/admin/questions/categories/reorder', {
        method: 'POST',
        body: { items: ordered.map((category) => ({ id: Number(category.id), parent_id: category.parent_id === null ? null : Number(category.parent_id) })) },
      });
      testData.categories = response.categories || [];
      synchroniseQuestionCategoryPresentation();
      if (linkDialog?.open) renderQuestionChoices();
      hub.toast('Categories reordered', 'The question hierarchy is up to date.');
    } catch (error) {
      hub.toast('Category was not moved', error.message, 'error', 5500);
      renderQuestionCategoryTree();
    } finally {
      questionCategoryManager?.classList.remove('is-saving');
      questionCategoryList?.classList.remove('is-saving');
    }
  }

  function moveQuestionCategoryWithKeyboard(event, categoryId) {
    if (!event.altKey || !['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight'].includes(event.key)) return;
    event.preventDefault();
    const category = questionCategoryById(categoryId);
    if (!category) return;
    const siblings = questionCategoriesData().filter((item) => item.parent_id === category.parent_id);
    const index = siblings.findIndex((item) => Number(item.id) === Number(categoryId));
    if (index < 0) return;
    if (event.key === 'ArrowLeft' && category.parent_id !== null) {
      saveQuestionCategoryMove(categoryId, Number(category.parent_id), 'after');
    } else if (event.key === 'ArrowRight' && index > 0) {
      saveQuestionCategoryMove(categoryId, Number(siblings[index - 1].id), 'inside');
    } else if (event.key === 'ArrowUp' && index > 0) {
      saveQuestionCategoryMove(categoryId, Number(siblings[index - 1].id), 'before');
    } else if (event.key === 'ArrowDown' && index < siblings.length - 1) {
      saveQuestionCategoryMove(categoryId, Number(siblings[index + 1].id), 'after');
    }
  }

  function questionCategoryInlineForm(mode, category) {
    const form = document.createElement('form');
    form.className = `question-category-inline-editor ${mode === 'create' ? 'is-create' : 'is-rename'}`;
    form.dataset.questionCategoryInlineForm = mode;
    form.dataset.categoryId = String(category.id);
    if (mode === 'create') form.dataset.parentId = String(category.id);
    const input = document.createElement('input');
    input.name = 'name';
    input.maxLength = 120;
    input.required = true;
    input.placeholder = mode === 'create' ? `New subcategory inside ${category.name}` : 'Category name';
    input.value = mode === 'rename' ? category.name : '';
    const save = document.createElement('button');
    save.type = 'submit';
    save.textContent = mode === 'create' ? 'Add' : 'Save';
    const cancel = document.createElement('button');
    cancel.type = 'button';
    cancel.dataset.questionCategoryInlineCancel = '';
    cancel.textContent = '×';
    cancel.setAttribute('aria-label', 'Cancel');
    form.append(input, save, cancel);
    return form;
  }

  function renderQuestionCategoryTree() {
    if (!questionCategoryTree) return;
    questionCategoryTree.replaceChildren();
    const rootDrop = document.createElement('div');
    rootDrop.className = 'question-category-root-drop';
    rootDrop.dataset.questionCategoryRootDrop = '';
    rootDrop.textContent = 'Drop here to move to the top level';
    questionCategoryTree.append(rootDrop);

    questionCategoriesData().forEach((category) => {
      const node = document.createElement('div');
      node.className = 'question-category-tree-node';
      node.dataset.questionCategoryNode = String(category.id);
      node.dataset.categoryDepth = String(category.depth || 0);
      node.dataset.categoryTone = String(questionCategoryTone(category.id));
      node.style.setProperty('--question-category-indent', `${Math.min(12, Number(category.depth) || 0) * 22}px`);
      const row = document.createElement('div');
      row.className = 'question-category-tree-row';
      row.dataset.categoryTone = String(questionCategoryTone(category.id));
      row.dataset.questionCategoryDropTarget = String(category.id);

      const handle = document.createElement('button');
      handle.type = 'button';
      handle.className = 'question-category-tree-handle';
      handle.dataset.questionCategoryDrag = String(category.id);
      handle.setAttribute('aria-label', `Move ${category.name}; drag or use Alt plus arrow keys`);
      handle.title = 'Drag to reorder or nest · Alt+↑/↓ to reorder · Alt+←/→ to outdent/nest';
      handle.innerHTML = '<i></i><i></i><i></i><i></i><i></i><i></i>';
      handle.addEventListener('keydown', (event) => moveQuestionCategoryWithKeyboard(event, Number(category.id)));
      bindQuestionPointerDrag(handle, {
        start: () => {
          draggedQuestionCategoryId = Number(category.id);
          node.classList.add('is-dragging');
          document.body.classList.add('is-question-dragging');
        },
        move: (event) => questionCategoryDropAtPoint(event, Number(category.id), 'tree'),
        end: () => {
          const drop = activeQuestionCategoryDrop;
          draggedQuestionCategoryId = null;
          node.classList.remove('is-dragging');
          document.body.classList.remove('is-question-dragging');
          clearQuestionCategoryDropState();
          if (drop) saveQuestionCategoryMove(Number(category.id), drop.targetId, drop.position);
        },
        cancel: () => {
          draggedQuestionCategoryId = null;
          node.classList.remove('is-dragging');
          document.body.classList.remove('is-question-dragging');
          clearQuestionCategoryDropState();
        },
      });

      const mark = document.createElement('span');
      mark.className = 'question-category-tree-mark';
      mark.append(createQuestionCategoryGlyph());
      const copy = document.createElement('span');
      copy.className = 'question-category-tree-copy';
      const strong = document.createElement('strong');
      strong.textContent = category.name;
      const small = document.createElement('small');
      small.textContent = `${Number(category.depth) > 0 ? `Level ${Number(category.depth) + 1} · Inside ${questionCategoryById(category.parent_id)?.name || 'parent category'}` : 'Level 1 · Top level'} · ${Number(category.total_question_count || 0)} question${Number(category.total_question_count || 0) === 1 ? '' : 's'}`;
      copy.append(strong, small);
      const actions = document.createElement('span');
      actions.className = 'question-category-tree-actions';
      const add = document.createElement('button');
      add.type = 'button';
      add.dataset.questionCategoryAddChild = String(category.id);
      add.textContent = '+';
      add.title = `Add a subcategory inside ${category.name}`;
      add.setAttribute('aria-label', add.title);
      const rename = document.createElement('button');
      rename.type = 'button';
      rename.dataset.questionCategoryRename = String(category.id);
      rename.textContent = '✎';
      rename.title = `Rename ${category.name}`;
      rename.setAttribute('aria-label', rename.title);
      actions.append(add, rename);
      row.append(handle, mark, copy, actions);
      node.append(row);

      questionCategoryTree.append(node);
    });
    refreshQuestionCategoryLinks(questionCategoryTree, ':scope > [data-question-category-node]', 'questionCategoryNode', 17);
  }

  questionCategoryManagerToggle?.addEventListener('click', () => {
    if (!questionCategoryManagerBody) return;
    const opening = questionCategoryManagerBody.hidden;
    questionCategoryManagerBody.hidden = !opening;
    questionCategoryManagerToggle.setAttribute('aria-expanded', opening ? 'true' : 'false');
    questionCategoryManagerToggle.textContent = opening ? 'Done organising' : 'Organise categories';
    if (opening && typeof questionCategoryManagerBody.animate === 'function') {
      questionCategoryManagerBody.animate([
        { opacity: 0, transform: 'translateY(-8px)' },
        { opacity: 1, transform: 'translateY(0)' },
      ], { duration: 180, easing: 'cubic-bezier(.2,.78,.25,1)' });
    }
  });

  questionCategoryManager?.addEventListener('click', (event) => {
    const cancel = event.target.closest('[data-question-category-inline-cancel]');
    if (cancel) {
      cancel.closest('[data-question-category-inline-form]')?.remove();
      return;
    }
    const add = event.target.closest('[data-question-category-add-child]');
    const rename = event.target.closest('[data-question-category-rename]');
    if (!add && !rename) return;
    const categoryId = Number((add || rename).dataset.questionCategoryAddChild || (add || rename).dataset.questionCategoryRename);
    const category = questionCategoryById(categoryId);
    const node = questionCategoryTree?.querySelector(`[data-question-category-node="${categoryId}"]`);
    if (!category || !node) return;
    questionCategoryTree.querySelectorAll('[data-question-category-inline-form]').forEach((form) => form.remove());
    const form = questionCategoryInlineForm(add ? 'create' : 'rename', category);
    node.append(form);
    window.setTimeout(() => form.elements.name.focus(), 20);
  });

  questionCategoryManager?.addEventListener('submit', async (event) => {
    const form = event.target.closest('[data-question-category-create], [data-question-category-inline-form]');
    if (!form) return;
    event.preventDefault();
    const mode = form.dataset.questionCategoryInlineForm || 'create';
    const submit = form.querySelector('[type="submit"]');
    setBusy(submit, true, mode === 'rename' ? 'Saving…' : 'Adding…');
    try {
      const categoryId = Number(form.dataset.categoryId) || null;
      const parentId = Number(form.dataset.parentId) || null;
      const response = await hub.api(mode === 'rename' ? `/api/admin/questions/categories/${categoryId}` : '/api/admin/questions/categories', {
        method: 'POST',
        body: mode === 'rename' ? { name: form.elements.name.value } : { name: form.elements.name.value, parent_id: parentId },
      });
      testData.categories = response.categories || [];
      form.reset?.();
      synchroniseQuestionCategoryPresentation();
      hub.toast(mode === 'rename' ? 'Category renamed' : 'Category added', mode === 'rename' ? 'Questions now use the new category name.' : 'The category is ready for questions.');
    } catch (error) {
      hub.toast(mode === 'rename' ? 'Category was not renamed' : 'Category was not added', error.message, 'error', 5500);
      setBusy(submit, false);
    }
  });

  questionCategoryIndex?.addEventListener('click', (event) => {
    const button = event.target.closest('[data-question-category-jump]');
    if (!button || !questionCategoryFilter) return;
    questionCategoryFilter.value = button.dataset.questionCategoryJump || '';
    if (questionCategoryFilter.value && expandQuestionAncestors(questionCategoryFilter.value, questionCollapsedParents)) saveQuestionCollapsedParents();
    filterQuestions(true);
    questionBrowserDisclosure?.setOpen(false);
  });
  questionBrowserSearch?.addEventListener('input', filterQuestionCategoryBrowser);
  questionCategoryIndex?.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape' || !questionCategoryIndex.open) return;
    event.preventDefault();
    event.stopPropagation();
    questionBrowserDisclosure?.setOpen(false);
  });

  renderQuestionCategoryTree();

  [...questionGroups, ...questionBranchHeaders].forEach((node) => {
    const handle = node.querySelector('[data-question-category-list-drag]');
    if (!handle) return;
    handle.addEventListener('keydown', (event) => moveQuestionCategoryWithKeyboard(event, Number(node.dataset.categoryId)));
    bindQuestionPointerDrag(handle, {
      start: () => {
        draggedQuestionCategoryId = Number(node.dataset.categoryId);
        node.classList.add('is-dragging');
        document.body.classList.add('is-question-dragging');
      },
      move: (event) => questionCategoryDropAtPoint(event, Number(node.dataset.categoryId), 'list'),
      end: () => {
        const drop = activeQuestionCategoryDrop;
        draggedQuestionCategoryId = null;
        node.classList.remove('is-dragging');
        document.body.classList.remove('is-question-dragging');
        clearQuestionCategoryDropState();
        if (drop) saveQuestionCategoryMove(Number(node.dataset.categoryId), drop.targetId, drop.position);
      },
      cancel: () => {
        draggedQuestionCategoryId = null;
        node.classList.remove('is-dragging');
        document.body.classList.remove('is-question-dragging');
        clearQuestionCategoryDropState();
      },
    });
  });

  let draggedQuestionRow = null;
  const clearQuestionRowDrop = () => {
    questionRows.forEach((row) => row.removeAttribute('data-question-drop-position'));
  };
  async function commitQuestionRowMove(movingRow, targetRow, position) {
    if (!movingRow || !targetRow || movingRow === targetRow || movingRow.parentElement !== targetRow.parentElement) return;
    const body = targetRow.parentElement;
    const before = [...body.querySelectorAll('[data-question-row]')];
    const previousOrder = new Map(before.map((item) => [item, item.dataset.displayOrder]));
    body.insertBefore(movingRow, position === 'after' ? targetRow.nextSibling : targetRow);
    clearQuestionRowDrop();
    const orderedRows = [...body.querySelectorAll('[data-question-row]')];
    if (orderedRows.every((item, index) => item === before[index])) return;
    const categoryId = Number(targetRow.dataset.categoryId);
    orderedRows.forEach((item, index) => { item.dataset.displayOrder = String((index + 1) * 100); });
    filterQuestions();
    try {
      await hub.api('/api/admin/questions/reorder', {
        method: 'POST',
        body: { category_id: categoryId, question_ids: orderedRows.map((item) => Number(item.dataset.questionId)) },
      });
      orderedRows.forEach((item, index) => {
        const question = byId(testData.questions, item.dataset.questionId);
        if (question) question.display_order = (index + 1) * 100;
      });
      hub.toast('Question order saved', 'The new order also appears when choosing questions for a test.');
    } catch (error) {
      before.forEach((item) => {
        item.dataset.displayOrder = previousOrder.get(item) || '0';
        body.append(item);
      });
      filterQuestions();
      hub.toast('Question order was not saved', error.message, 'error', 5500);
    }
  }
  questionRows.forEach((row) => {
    const handle = row.querySelector('[data-question-row-drag]');
    if (!handle) return;
    handle.addEventListener('keydown', (event) => {
      if (!event.altKey || !['ArrowUp', 'ArrowDown'].includes(event.key)) return;
      event.preventDefault();
      if (questionSort?.value !== 'manual') {
        hub.toast('Choose Custom order', 'Switch the Sort control to Custom order before moving questions.');
        return;
      }
      const visibleRows = [...row.parentElement.querySelectorAll('[data-question-row]')].filter((item) => !item.hidden);
      const index = visibleRows.indexOf(row);
      const target = visibleRows[index + (event.key === 'ArrowUp' ? -1 : 1)];
      if (target) commitQuestionRowMove(row, target, event.key === 'ArrowUp' ? 'before' : 'after');
    });
    bindQuestionPointerDrag(handle, {
      start: () => {
        if (questionSort?.value !== 'manual') {
          hub.toast('Choose Custom order', 'Switch the Sort control to Custom order before dragging questions.');
          return false;
        }
        draggedQuestionRow = row;
        row.classList.add('is-dragging');
        document.body.classList.add('is-question-dragging');
      },
      move: (event) => {
        clearQuestionRowDrop();
        const target = document.elementFromPoint(event.clientX, event.clientY)?.closest('[data-question-row]');
        if (!target || target === row || target.hidden || target.parentElement !== row.parentElement) return;
        target.dataset.questionDropPosition = event.clientY < target.getBoundingClientRect().top + target.getBoundingClientRect().height / 2 ? 'before' : 'after';
      },
      end: () => {
        const target = row.parentElement.querySelector('[data-question-drop-position]');
        const position = target?.dataset.questionDropPosition;
        draggedQuestionRow = null;
        row.classList.remove('is-dragging');
        document.body.classList.remove('is-question-dragging');
        clearQuestionRowDrop();
        if (target && position) commitQuestionRowMove(row, target, position);
      },
      cancel: () => {
        draggedQuestionRow = null;
        row.classList.remove('is-dragging');
        document.body.classList.remove('is-question-dragging');
        clearQuestionRowDrop();
      },
    });
  });

  const sortQuestionRows = () => {
    const mode = questionSort?.value || 'manual';
    questionPanel?.classList.toggle('is-manual-order', mode === 'manual');
    questionGroups.forEach((group) => {
      const body = group.querySelector('tbody');
      if (!body) return;
      [...group.querySelectorAll('[data-question-row]')].sort((left, right) => {
        if (mode === 'manual') {
          const leftOrder = Number(left.dataset.displayOrder) || 0;
          const rightOrder = Number(right.dataset.displayOrder) || 0;
          if (leftOrder > 0 && rightOrder > 0) return leftOrder - rightOrder || Number(left.dataset.questionId) - Number(right.dataset.questionId);
          if (leftOrder > 0) return -1;
          if (rightOrder > 0) return 1;
        }
        if (mode === 'alpha') return (left.dataset.question || '').localeCompare(right.dataset.question || '', 'en-GB');
        if (mode === 'used') return Number(right.dataset.testCount) - Number(left.dataset.testCount) || Number(right.dataset.updatedAt) - Number(left.dataset.updatedAt);
        if (mode === 'points') return Number(right.dataset.points) - Number(left.dataset.points) || Number(right.dataset.updatedAt) - Number(left.dataset.updatedAt);
        return Number(right.dataset.updatedAt) - Number(left.dataset.updatedAt) || Number(right.dataset.questionId) - Number(left.dataset.questionId);
      }).forEach((row) => body.append(row));
    });
  };

  const filterQuestions = (resetPage = false) => {
    if (resetPage) questionPage = 1;
    sortQuestionRows();
    const query = questionSearch?.value.trim().toLowerCase() || '';
    const category = questionCategoryFilter?.value || '';
    questionCategoryIndex?.querySelectorAll('[data-question-category-jump]').forEach((button) => {
      const active = button.dataset.questionCategoryJump === category;
      button.classList.toggle('is-active', active);
      button.setAttribute('aria-pressed', active ? 'true' : 'false');
    });
    syncQuestionCategoryBrowser();
    const categoryBranch = category === '' ? null : questionCategoryDescendants(category);
    const selectedTest = questionTestFilter?.value ? byId(testData.tests, questionTestFilter.value) : null;
    const testQuestionIds = selectedTest ? new Set((selectedTest.question_ids || []).map(Number)) : null;
    const status = questionStatusFilter?.value || 'active';
    const type = questionTypeFilter?.value || '';
    const matches = [];
    const groupMatches = new Map();
    questionGroups.forEach((group) => {
      const matchesInGroup = [];
      group.querySelectorAll('[data-question-row]').forEach((row) => {
        const rowActive = row.dataset.active === '1';
        const visible = (query === '' || (row.dataset.search || '').includes(query))
          && (!categoryBranch || categoryBranch.has(Number(row.dataset.categoryId)))
          && (!testQuestionIds || testQuestionIds.has(Number(row.dataset.questionId)))
          && (type === '' || row.dataset.type === type)
          && (status === 'all' || (status === 'active' ? rowActive : !rowActive));
        if (visible) {
          matches.push(row);
          matchesInGroup.push(row);
        }
      });
      groupMatches.set(group, matchesInGroup);
      const activeMatches = matchesInGroup.filter((row) => row.dataset.active === '1').length;
      const count = group.querySelector('[data-question-group-count]');
      if (count) count.textContent = `${matchesInGroup.length} match${matchesInGroup.length === 1 ? '' : 'es'} · ${activeMatches} active`;
      const total = group.querySelector('.question-category-count');
      if (total) total.textContent = String(matchesInGroup.length);
    });

    const pageSize = questionPageSize?.value === 'all' ? Math.max(1, matches.length) : Math.max(1, Number(questionPageSize?.value) || 25);
    const totalPages = Math.max(1, Math.ceil(matches.length / pageSize));
    questionPage = Math.min(Math.max(1, questionPage), totalPages);
    const firstIndex = (questionPage - 1) * pageSize;
    const pageRows = new Set(matches.slice(firstIndex, firstIndex + pageSize));
    questionRows.forEach((row) => { row.hidden = !pageRows.has(row); });

    questionGroups.forEach((group) => {
      const visibleInGroup = (groupMatches.get(group) || []).some((row) => pageRows.has(row));
      group.hidden = !visibleInGroup;
    });
    const visibleGroupIds = new Set(questionGroups.filter((group) => !group.hidden).map((group) => Number(group.dataset.categoryId)));
    const visibleParentIds = new Set();
    visibleGroupIds.forEach((id) => {
      let parentId = questionCategoryById(id)?.parent_id;
      const visited = new Set();
      while (parentId !== null && parentId !== undefined && !visited.has(Number(parentId))) {
        visited.add(Number(parentId));
        visibleParentIds.add(Number(parentId));
        parentId = questionCategoryById(parentId)?.parent_id;
      }
    });
    questionBranchHeaders.forEach((branch) => {
      const id = Number(branch.dataset.categoryId);
      branch.hidden = !visibleParentIds.has(id) || visibleGroupIds.has(id);
    });
    [...questionGroups, ...questionBranchHeaders].forEach((node) => {
      const categoryId = String(node.dataset.categoryId);
      if (questionHasCollapsedAncestor(categoryId, questionCollapsedParents)) node.hidden = true;
      node.querySelectorAll('[data-question-parent-toggle]').forEach((toggle) => {
        const expanded = !questionCollapsedParents.has(categoryId);
        toggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
        toggle.setAttribute('aria-label', `${expanded ? 'Collapse' : 'Expand'} subcategories under ${questionCategoryById(categoryId)?.name || 'category'}`);
        toggle.title = `${expanded ? 'Collapse' : 'Expand'} subcategories`;
      });
    });
    refreshQuestionCategoryLinks(questionCategoryList, ':scope > [data-question-group], :scope > [data-question-branch]', 'categoryId', 17);

    if (questionSummary) {
      const shownFrom = matches.length === 0 ? 0 : firstIndex + 1;
      const shownTo = Math.min(firstIndex + pageSize, matches.length);
      questionSummary.textContent = `Showing ${shownFrom}–${shownTo} of ${matches.length} matching question${matches.length === 1 ? '' : 's'}`;
    }
    if (questionPager) questionPager.hidden = matches.length === 0 || totalPages === 1;
    if (questionPageLabel) questionPageLabel.textContent = `Page ${questionPage} of ${totalPages}`;
    if (questionPagePrevious) questionPagePrevious.disabled = questionPage <= 1;
    if (questionPageNext) questionPageNext.disabled = questionPage >= totalPages;
    const empty = document.querySelector('[data-question-filter-empty]');
    if (empty) empty.hidden = matches.length > 0 || testData.questions.length === 0;
  };
  questionSearch?.addEventListener('input', () => filterQuestions(true));
  questionCategoryFilter?.addEventListener('change', () => {
    if (questionCategoryFilter.value && expandQuestionAncestors(questionCategoryFilter.value, questionCollapsedParents)) saveQuestionCollapsedParents();
  });
  [questionCategoryFilter, questionTestFilter, questionStatusFilter, questionTypeFilter, questionSort, questionPageSize].forEach((control) => control?.addEventListener('change', () => filterQuestions(true)));
  questionPagePrevious?.addEventListener('click', () => { questionPage -= 1; filterQuestions(); });
  questionPageNext?.addEventListener('click', () => { questionPage += 1; filterQuestions(); });
  document.querySelector('[data-question-expand-all]')?.addEventListener('click', () => {
    questionCollapsedParents.clear();
    saveQuestionCollapsedParents();
    questionGroups.filter((group) => !group.hidden).forEach((group) => {
      group.open = true;
      questionExpandedCategories.add(group.dataset.categoryId || '');
    });
    saveQuestionExpandedCategories();
    filterQuestions();
  });
  document.querySelector('[data-question-collapse-all]')?.addEventListener('click', () => {
    questionGroups.forEach((group) => { group.open = false; });
    questionExpandedCategories.clear();
    saveQuestionExpandedCategories();
    questionCategoryList?.querySelectorAll('[data-question-parent-toggle]').forEach((toggle) => questionCollapsedParents.add(String(toggle.dataset.questionParentToggle)));
    saveQuestionCollapsedParents();
    filterQuestions();
  });
  const questionDensity = document.querySelector('[data-question-density]');
  const setQuestionDensity = (compact) => {
    questionPanel?.classList.toggle('is-compact', compact);
    if (questionDensity) {
      questionDensity.setAttribute('aria-pressed', compact ? 'true' : 'false');
      questionDensity.textContent = compact ? 'Compact view' : 'Comfortable view';
    }
    try { window.localStorage.setItem('erc-question-bank-density', compact ? 'compact' : 'comfortable'); } catch { /* Storage can be unavailable in restricted browsers. */ }
  };
  let compactQuestions = true;
  try { compactQuestions = window.localStorage.getItem('erc-question-bank-density') !== 'comfortable'; } catch { /* Keep the compact default. */ }
  setQuestionDensity(compactQuestions);
  questionDensity?.addEventListener('click', () => setQuestionDensity(!questionPanel?.classList.contains('is-compact')));
  synchroniseQuestionCategoryPresentation({ rerenderTree: false, refilter: false });
  filterQuestions();

  const initialsDialog = document.querySelector('[data-initials-dialog]');
  const initialsForm = document.querySelector('[data-initials-form]');
  if (initialsDialog && initialsForm) {
    let activeAccount = null;
    const colourInput = initialsForm.elements.avatar_colour;
    const colourOutput = initialsForm.querySelector('[data-avatar-colour-value]');
    const avatarPreview = initialsForm.querySelector('[data-avatar-preview]');
    const currentColourValue = () => colourInput.dataset.automatic === '1' ? '' : colourInput.value.toUpperCase();
    const syncAvatarPreview = () => {
      if (!activeAccount) return;
      const automaticColour = initialsForm.elements.automatic_colour.value;
      const displayColour = colourInput.dataset.automatic === '1' ? automaticColour : colourInput.value.toUpperCase();
      if (colourOutput) colourOutput.value = `${displayColour}${colourInput.dataset.automatic === '1' ? ' · automatic' : ''}`;
      const entered = initialsForm.elements.initials.value.trim();
      if (avatarPreview) {
        avatarPreview.textContent = entered || String(activeAccount.initials || activeAccount.display_name || activeAccount.username || '—').slice(0, 2).toUpperCase();
        hub.applyAvatar(avatarPreview, { ...activeAccount, avatar_colour: displayColour });
      }
    };
    const saveIdentity = async (value, avatarColour = currentColourValue()) => {
      const submit = initialsForm.querySelector('[type="submit"]'); setBusy(submit, true);
      try {
        await hub.api(`/api/admin/users/${initialsForm.elements.user_id.value}/initials`, {
          method: 'POST',
          body: { initials: value, avatar_colour: avatarColour },
        });
        successReload('Avatar updated', 'The person’s initials and fixed colour are now used throughout the Hub.');
      } catch (error) { hub.toast('Could not update avatar', error.message, 'error', 5500); setBusy(submit, false); }
    };
    document.querySelectorAll('[data-edit-initials]').forEach((button) => button.addEventListener('click', () => {
      const account = byId(peopleData, button.dataset.editInitials);
      if (!account) return;
      activeAccount = account;
      initialsForm.reset();
      initialsForm.elements.user_id.value = account.id;
      initialsForm.elements.initials.value = account.initials || '';
      const automaticColour = hub.avatarColour({ ...account, avatar_colour: '' });
      initialsForm.elements.automatic_colour.value = automaticColour;
      colourInput.value = account.avatar_colour || automaticColour;
      colourInput.dataset.automatic = account.avatar_colour ? '0' : '1';
      initialsForm.querySelector('[data-initials-title]').textContent = `Avatar for ${account.display_name || account.username}`;
      syncAvatarPreview();
      hub.showDialog(initialsDialog);
      window.setTimeout(() => initialsForm.elements.initials.focus(), 30);
    }));
    initialsForm.elements.initials.addEventListener('input', (event) => {
      event.target.value = event.target.value.toUpperCase().replace(/\s+/g, '');
      syncAvatarPreview();
    });
    colourInput.addEventListener('input', () => { colourInput.dataset.automatic = '0'; syncAvatarPreview(); });
    initialsForm.querySelector('[data-reset-avatar-colour]').addEventListener('click', () => {
      colourInput.dataset.automatic = '1';
      colourInput.value = initialsForm.elements.automatic_colour.value;
      syncAvatarPreview();
    });
    initialsForm.addEventListener('submit', (event) => { event.preventDefault(); saveIdentity(initialsForm.elements.initials.value.trim()); });
    initialsForm.querySelector('[data-reset-initials]').addEventListener('click', () => saveIdentity(''));
  }
  document.querySelector('[data-leave-account-filter]')?.addEventListener('change', (event) => {
    event.currentTarget.form.requestSubmit();
  });
  attachSearch('[data-balance-search]', '[data-balance-row]');
  attachSearch('[data-people-search]', '[data-person-row]');
  attachSearch('[data-position-power-search]', '[data-position-power-row]');
  attachSearch('[data-user-power-search]', '[data-user-power-row]');
})();

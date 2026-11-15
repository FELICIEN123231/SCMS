(function () {
  'use strict';

  var config = window.SCMS_CARD_GENERATOR;
  if (!config || !document.querySelector('.card-generator') || !document.getElementById('generator-card-type')) return;

  var state = {
    cardType: 'student',
    staffSource: 'staff',
    page: 1,
    pages: 1,
    totalPeople: 0,
    peopleRequestId: 0,
    selectedIds: new Set(),
    allMatching: false,
    cards: [],
    skipped: [],
    currentIndex: 0,
    request: null,
    batchKey: null,
    saved: false,
    orientation: 'landscape',
    busy: false
  };

  var el = {
    cardType: document.getElementById('generator-card-type'),
    sourceType: document.getElementById('generator-source-type'),
    template: document.getElementById('generator-template'),
    templateNote: document.getElementById('generator-template-note'),
    search: document.getElementById('generator-search'),
    classFilter: document.getElementById('generator-class'),
    departmentFilter: document.getElementById('generator-department'),
    sectionFilter: document.getElementById('generator-section'),
    roleFilter: document.getElementById('generator-role'),
    peopleList: document.getElementById('generator-people-list'),
    peopleCount: document.getElementById('generator-people-count'),
    selectPage: document.getElementById('generator-select-page'),
    selectMatching: document.getElementById('generator-select-matching'),
    selectionNote: document.getElementById('generator-selection-note'),
    pagePrev: document.getElementById('generator-page-prev'),
    pageNext: document.getElementById('generator-page-next'),
    pageLabel: document.getElementById('generator-page-label'),
    issueDate: document.getElementById('generator-issue-date'),
    expiryDate: document.getElementById('generator-expiry-date'),
    previewButton: document.getElementById('generator-preview-button'),
    message: document.getElementById('generator-message'),
    currentCard: document.getElementById('generator-current-card'),
    reviewItems: document.getElementById('generator-review-items'),
    reviewSearch: document.getElementById('generator-review-search'),
    skippedList: document.getElementById('generator-skipped-list'),
    previewPosition: document.getElementById('generator-preview-position'),
    prevCard: document.getElementById('generator-prev-card'),
    nextCard: document.getElementById('generator-next-card'),
    orientation: document.getElementById('generator-orientation'),
    cardSize: document.getElementById('generator-card-size'),
    warnings: document.getElementById('generator-card-warnings'),
    backSetup: document.getElementById('generator-back-setup'),
    saveButton: document.getElementById('generator-save-button'),
    resultTitle: document.getElementById('generator-result-title'),
    resultSummary: document.getElementById('generator-result-summary'),
    batchReference: document.getElementById('generator-batch-reference'),
    exportFormat: document.getElementById('generator-export-format'),
    pdfLayout: document.getElementById('generator-pdf-layout'),
    pdfLayoutField: document.getElementById('generator-pdf-layout-field'),
    paperSize: document.getElementById('generator-paper-size'),
    paperSizeField: document.getElementById('generator-paper-size-field'),
    exportOrientation: document.getElementById('generator-export-orientation'),
    exportCount: document.getElementById('generator-export-count'),
    exportCountLabel: document.getElementById('generator-export-count-label'),
    exportDimensions: document.getElementById('generator-export-dimensions'),
    exportFilename: document.getElementById('generator-export-filename'),
    downloadButton: document.getElementById('generator-download-button'),
    renderSurface: document.getElementById('generator-render-surface')
  };

  function todayString() {
    var now = new Date();
    return now.getFullYear() + '-' + String(now.getMonth() + 1).padStart(2, '0') + '-' + String(now.getDate()).padStart(2, '0');
  }

  function dateInYears(years) {
    var date = new Date();
    date.setFullYear(date.getFullYear() + years);
    return date.getFullYear() + '-' + String(date.getMonth() + 1).padStart(2, '0') + '-' + String(date.getDate()).padStart(2, '0');
  }

  el.issueDate.value = todayString();
  el.expiryDate.value = dateInYears(3);

  function setMessage(message, isError) {
    el.message.hidden = !message;
    el.message.textContent = message || '';
    el.message.classList.toggle('is-error', Boolean(isError));
  }

  function setBusy(busy, button) {
    state.busy = busy;
    if (button) {
      button.disabled = busy;
      button.setAttribute('aria-busy', busy ? 'true' : 'false');
    }
  }

  function setStep(step) {
    document.querySelectorAll('[data-step-panel]').forEach(function (panel) {
      panel.hidden = panel.getAttribute('data-step-panel') !== step;
    });
    document.querySelectorAll('[data-step-indicator]').forEach(function (indicator, index) {
      var names = ['setup', 'preview', 'export'];
      indicator.classList.toggle('is-current', names[index] === step);
      indicator.classList.toggle('is-complete', index < names.indexOf(step));
    });
    setMessage('', false);
    window.scrollTo({ top: 0, behavior: 'smooth' });
  }

  function filters() {
    var result = {
      search: el.search.value.trim(),
      class_id: null,
      department: '',
      section: '',
      role: ''
    };
    if (state.cardType === 'student') {
      result.class_id = el.classFilter.value;
      result.section = el.sectionFilter.value.trim();
    } else {
      result.department = state.staffSource === 'staff' ? el.departmentFilter.value : '';
      result.role = el.roleFilter.value.trim();
    }
    return result;
  }

  function selectedCount() {
    return state.allMatching ? state.totalPeople : state.selectedIds.size;
  }

  function updateSummary() {
    var count = selectedCount();
    document.getElementById('generator-selected-count').textContent = String(count);
    document.getElementById('generator-summary-type').textContent = state.cardType === 'student' ? 'Student' : 'Staff';
    document.getElementById('generator-summary-template').textContent = el.template.options[el.template.selectedIndex]
      ? el.template.options[el.template.selectedIndex].textContent
      : 'Choose a template';
    el.previewButton.disabled = !config.canGenerate || count < 1 || count > 100 || !el.template.value || state.busy;
    el.selectMatching.disabled = state.totalPeople < 1 || state.totalPeople > 100;
    el.selectMatching.textContent = state.totalPeople > 100
      ? 'Narrow filters (' + state.totalPeople + ' matching)'
      : 'Select all matching' + (state.totalPeople ? ' (' + state.totalPeople + ')' : '');
    el.selectionNote.textContent = state.allMatching
      ? 'All ' + state.totalPeople + ' people matching these filters are selected. Refine the filters if there are more than 100.'
      : state.totalPeople > 100
        ? state.selectedIds.size + ' selected. Narrow filters to select all matching (' + state.totalPeople + ' found; limit 100).'
        : state.selectedIds.size + ' selected across this list. Maximum batch size is 100.';
  }

  function cardTypeMetadata() {
    var student = state.cardType === 'student';
    document.getElementById('generator-source-filter').hidden = student;
    document.getElementById('generator-class-filter').hidden = !student;
    document.getElementById('generator-section-filter').hidden = !student;
    document.getElementById('generator-department-filter').hidden = student || state.staffSource === 'user';
    document.getElementById('generator-role-filter').hidden = student;
    document.getElementById('generator-code-heading').textContent = student ? 'Student ID' : (state.staffSource === 'user' ? 'Username' : 'Employee ID');
    document.getElementById('generator-meta-heading').textContent = student ? 'Class' : (state.staffSource === 'user' ? 'Account role' : 'Department / role');
  }

  function loadTemplates() {
    var typeTemplates = config.templates.filter(function (template) {
      return template.card_type === state.cardType;
    });
    el.template.innerHTML = '';
    var placeholder = document.createElement('option');
    placeholder.value = '';
    placeholder.textContent = typeTemplates.length ? 'Select a template' : 'No active template available';
    el.template.appendChild(placeholder);
    typeTemplates.forEach(function (template) {
      var option = document.createElement('option');
      option.value = template.id;
      option.textContent = template.name + (Number(template.is_default) === 1 ? ' · Default' : '');
      option.dataset.orientation = template.orientation || 'landscape';
      el.template.appendChild(option);
    });
    var defaultTemplate = typeTemplates.find(function (template) { return Number(template.is_default) === 1; }) || typeTemplates[0];
    if (defaultTemplate) el.template.value = String(defaultTemplate.id);
    el.templateNote.textContent = typeTemplates.length
      ? 'Only active ' + state.cardType + ' templates from this school are available.'
      : 'Create and activate a ' + state.cardType + ' template before generating cards.';
    updateSummary();
  }

  function fillFilters() {
    el.classFilter.innerHTML = '<option value="">All classes</option>';
    el.departmentFilter.innerHTML = '<option value="">All departments</option>';
    config.departments.forEach(function (department) {
      var option = document.createElement('option');
      option.value = department;
      option.textContent = department;
      el.departmentFilter.appendChild(option);
    });
  }

  async function loadClasses() {
    var selectedClass = el.classFilter.value;
    el.classFilter.disabled = true;
    el.classFilter.innerHTML = '<option value="">Loading classes…</option>';
    var loaded = false;
    try {
      var result = await requestApi({ action: 'classes' });
      if (!Array.isArray(result.classes)) throw new Error('The server returned an invalid class list.');
      el.classFilter.innerHTML = '<option value="">All classes</option>';
      result.classes.forEach(function (classItem) {
        var option = document.createElement('option');
        option.value = String(classItem.id);
        option.textContent = classItem.class_name + (classItem.section ? ' · ' + classItem.section : '');
        el.classFilter.appendChild(option);
      });
      if (Array.prototype.some.call(el.classFilter.options, function (option) { return option.value === selectedClass; })) {
        el.classFilter.value = selectedClass;
      }
      loaded = true;
      if (state.cardType === 'student' && selectedClass !== el.classFilter.value) filtersChanged();
    } catch (error) {
      el.classFilter.innerHTML = '<option value="">Unable to load classes</option>';
      setMessage(error.message, true);
    } finally {
      el.classFilter.disabled = !loaded;
    }
  }

  function renderPeople(people) {
    el.peopleList.innerHTML = '';
    if (!people.length) {
      var empty = document.createElement('tr');
      empty.innerHTML = '<td colspan="4" class="generator-empty-cell">No active people match these filters.</td>';
      el.peopleList.appendChild(empty);
      el.selectPage.checked = false;
      el.selectPage.indeterminate = false;
      return;
    }

    people.forEach(function (person) {
      var row = document.createElement('tr');
      var checkboxCell = document.createElement('td');
      var checkbox = document.createElement('input');
      checkbox.type = 'checkbox';
      checkbox.className = 'generator-person-check';
      checkbox.checked = !state.allMatching && state.selectedIds.has(Number(person.id));
      checkbox.disabled = state.allMatching;
      checkbox.setAttribute('aria-label', 'Select ' + person.first_name + ' ' + person.last_name);
      checkbox.dataset.personId = person.id;
      checkboxCell.appendChild(checkbox);

      var nameCell = document.createElement('td');
      var name = document.createElement('span');
      name.className = 'generator-person-name';
      name.textContent = [person.first_name, person.last_name].filter(Boolean).join(' ');
      var email = document.createElement('span');
      email.className = 'generator-person-email';
      email.textContent = person.person_email || 'No email address';
      nameCell.appendChild(name);
      nameCell.appendChild(email);

      var codeCell = document.createElement('td');
      codeCell.textContent = person.person_code || '—';
      var metaCell = document.createElement('td');
      metaCell.textContent = person.class_name
        ? person.class_name + (person.section ? ' · ' + person.section : '')
        : [person.department, person.person_role].filter(Boolean).join(' · ') || '—';
      row.appendChild(checkboxCell);
      row.appendChild(nameCell);
      row.appendChild(codeCell);
      row.appendChild(metaCell);
      el.peopleList.appendChild(row);
    });
    updateSelectPageState();
  }

  function updateSelectPageState() {
    var boxes = Array.prototype.slice.call(el.peopleList.querySelectorAll('[data-person-id]'));
    var checked = boxes.filter(function (box) { return box.checked; }).length;
    el.selectPage.disabled = state.allMatching;
    el.selectPage.checked = boxes.length > 0 && checked === boxes.length && !state.allMatching;
    el.selectPage.indeterminate = checked > 0 && checked < boxes.length;
  }

  async function requestApi(body) {
    var response = await fetch(config.apiUrl, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
      body: JSON.stringify(Object.assign({ csrf_token: config.csrfToken }, body))
    });
    var result;
    try {
      result = await response.json();
    } catch (error) {
      throw new Error('The server returned an unreadable response. Please refresh and try again.');
    }
    if (!response.ok) throw new Error(result.error || 'The request could not be completed.');
    return result;
  }

  async function loadPeople() {
    if (!el.peopleList) return;
    var requestId = ++state.peopleRequestId;
    el.peopleList.innerHTML = '<tr><td colspan="4" class="generator-empty-cell">Loading people…</td></tr>';
    el.peopleCount.textContent = 'Loading…';
    try {
      var result = await requestApi({
        action: 'people',
        card_type: state.cardType,
        source_type: state.cardType === 'student' ? 'student' : state.staffSource,
        page: state.page,
        filters: filters()
      });
      if (requestId !== state.peopleRequestId) return;
      state.totalPeople = result.total;
      state.pages = result.pages;
      el.pageLabel.textContent = 'Page ' + result.page + ' of ' + result.pages;
      el.pagePrev.disabled = result.page <= 1;
      el.pageNext.disabled = result.page >= result.pages;
      el.peopleCount.textContent = result.total + ' active ' + (state.cardType === 'student' ? 'students' : 'staff');
      renderPeople(result.people);
      updateSummary();
    } catch (error) {
      if (requestId !== state.peopleRequestId) return;
      el.peopleList.innerHTML = '';
      var row = document.createElement('tr');
      var cell = document.createElement('td');
      cell.colSpan = 4;
      cell.className = 'generator-empty-cell';
      cell.textContent = error.message;
      row.appendChild(cell);
      el.peopleList.appendChild(row);
      el.peopleCount.textContent = 'Unable to load people';
      setMessage(error.message, true);
    }
  }

  function resetReview() {
    state.request = null;
    state.batchKey = null;
    state.saved = false;
  }

  function buildRequest() {
    return {
      card_type: state.cardType,
      source_type: state.cardType === 'student' ? 'student' : state.staffSource,
      template_id: Number(el.template.value),
      all_matching: state.allMatching,
      ids: state.allMatching ? [] : Array.from(state.selectedIds),
      filters: filters(),
      issue_date: el.issueDate.value || null,
      expiry_date: el.expiryDate.value || null
    };
  }

  function renderReviewList() {
    var search = el.reviewSearch.value.trim().toLowerCase();
    el.reviewItems.innerHTML = '';
    var visible = state.cards.filter(function (card) {
      return !search || card.name.toLowerCase().includes(search) || String(card.person_code || '').toLowerCase().includes(search);
    });
    visible.forEach(function (card) {
      var originalIndex = state.cards.indexOf(card);
      var button = document.createElement('button');
      button.type = 'button';
      button.className = 'generator-review-item' + (originalIndex === state.currentIndex ? ' is-active' : '');
      button.dataset.cardIndex = originalIndex;
      var number = document.createElement('span');
      number.textContent = String(originalIndex + 1).padStart(2, '0');
      var person = document.createElement('span');
      var name = document.createElement('strong');
      name.textContent = card.name;
      var code = document.createElement('small');
      code.textContent = card.person_code || 'ID unavailable';
      person.appendChild(name);
      person.appendChild(code);
      var warning = document.createElement('span');
      warning.className = 'generator-warning-count';
      warning.textContent = card.warnings.length ? card.warnings.length + ' warning' + (card.warnings.length === 1 ? '' : 's') : 'Ready';
      button.appendChild(number);
      button.appendChild(person);
      button.appendChild(warning);
      el.reviewItems.appendChild(button);
    });

    el.skippedList.hidden = state.skipped.length === 0;
    el.skippedList.innerHTML = '';
    if (state.skipped.length) {
      var title = document.createElement('strong');
      title.textContent = 'Skipped existing cards (' + state.skipped.length + ')';
      el.skippedList.appendChild(title);
      state.skipped.forEach(function (item) {
        var line = document.createElement('div');
        line.textContent = item.name + ' — ' + item.reason;
        el.skippedList.appendChild(line);
      });
    }
    document.getElementById('generator-review-valid').textContent = String(state.cards.length);
    document.getElementById('generator-review-skipped').textContent = String(state.skipped.length);
  }

  function applyCardOrientation(node, orientation) {
    node.classList.toggle('scms-card-portrait', orientation === 'portrait');
    node.style.width = orientation === 'portrait' ? '53.98mm' : '85.60mm';
    node.style.height = orientation === 'portrait' ? '85.60mm' : '53.98mm';
    node.dataset.cardOrientation = orientation;
  }

  function mixHexColors(first, second, firstWeight) {
    var firstMatch = /^#([0-9a-f]{6})$/i.exec(first);
    var secondMatch = /^#([0-9a-f]{6})$/i.exec(second);
    if (!firstMatch || !secondMatch) return null;
    var firstHex = firstMatch[1];
    var secondHex = secondMatch[1];
    var mixed = '';
    for (var index = 0; index < 6; index += 2) {
      var firstChannel = parseInt(firstHex.slice(index, index + 2), 16);
      var secondChannel = parseInt(secondHex.slice(index, index + 2), 16);
      mixed += Math.round(firstChannel * firstWeight + secondChannel * (1 - firstWeight))
        .toString(16).padStart(2, '0');
    }
    return '#' + mixed;
  }

  function applyExportSafeColors(node) {
    var primary = (node.style.getPropertyValue('--scms-school-primary') || '').trim();
    if (!primary && window.getComputedStyle) {
      primary = window.getComputedStyle(node).getPropertyValue('--scms-school-primary').trim();
    }
    if (!primary) primary = '#123d75';
    if (node.classList.contains('scms-card-id1')) {
      var dark1 = mixHexColors(primary, '#071d3b', 0.25);
      var heading1 = mixHexColors(primary, '#0879fa', 0.60);
      if (dark1) node.style.setProperty('--scms-id1-dark', dark1);
      if (heading1) node.style.setProperty('--scms-id1-heading', heading1);
    } else if (node.classList.contains('scms-card-id2')) {
      var dark2 = mixHexColors(primary, '#071d3b', 0.25);
      var heading2 = mixHexColors(primary, '#0879fa', 0.60);
      if (dark2) node.style.setProperty('--scms-id2-dark', dark2);
      if (heading2) node.style.setProperty('--scms-id2-heading', heading2);
    } else if (node.classList.contains('scms-card-id3')) {
      var dark3 = mixHexColors(primary, '#001f08', 0.30);
      var heading3 = mixHexColors(primary, '#000000', 0.85);
      if (dark3) node.style.setProperty('--scms-id3-dark', dark3);
      if (heading3) node.style.setProperty('--scms-id3-heading', heading3);
    }
  }

  function applyOrientation(card) {
    if (!card) return;
    var node = el.currentCard.querySelector('.scms-card-print');
    if (!node) return;
    applyCardOrientation(node, state.orientation);
  }

  function renderQrCodes(root, card) {
    if (typeof window.QRCode !== 'function') {
      throw new Error('The QR code library is unavailable. Check your connection and reload the page.');
    }
    root.querySelectorAll('.scms-card-qr').forEach(function (container) {
      container.textContent = '';
      if (!container.closest('.scms-card-id1') && !container.closest('.scms-card-id2') && !container.closest('.scms-card-id3')) {
        container.style.width = '8mm';
        container.style.height = '8mm';
        container.style.maxWidth = '8mm';
        container.style.flex = '0 0 8mm';
        container.style.display = 'grid';
        container.style.placeItems = 'center';
        container.style.overflow = 'hidden';
      }
      var qrResolution = container.closest('.scms-card-id3') ? 384 : 256;
      var qrPayloadText = String(card.qr_payload || card.card_number || '');
      // Ensure relative verification URLs are converted to full absolute URLs for phone camera recognition
      if (qrPayloadText && !qrPayloadText.startsWith('http://') && !qrPayloadText.startsWith('https://') && !qrPayloadText.startsWith('{')) {
        if (qrPayloadText.includes('verify.php') || qrPayloadText.startsWith('/')) {
          var basePath = window.location.pathname.substring(0, window.location.pathname.lastIndexOf('/') + 1);
          qrPayloadText = qrPayloadText.startsWith('/')
            ? window.location.origin + qrPayloadText
            : window.location.origin + basePath + qrPayloadText;
        }
      }
      new window.QRCode(container, {
        text: qrPayloadText,
        width: qrResolution,
        height: qrResolution,
        correctLevel: window.QRCode.CorrectLevel.M
      });
    });
  }

  function scmsFitSchoolName(scope) {
    var elements = scope ? scope.querySelectorAll('.scms-card-school') : document.querySelectorAll('.scms-card-school');
    elements.forEach(function (el) {
      var container = el.closest('.scms-card-id1-title') || el.closest('.scms-card-id2-title') || el.closest('.scms-card-id3-header') || el.parentElement;
      if (!container) return;
      var maxWidth = container.clientWidth - 4;
      if (maxWidth <= 0) return;
      var maxHeight = container.clientHeight || 45;
      var currentSize = parseFloat(window.getComputedStyle(el).fontSize) || 10.5;
      while ((el.scrollHeight > maxHeight || el.scrollWidth > maxWidth) && currentSize > 5.2) {
        currentSize -= 0.3;
        el.style.fontSize = currentSize + 'px';
        el.style.lineHeight = '1.05';
      }
    });
  }

  function showCurrentCard() {
    var card = state.cards[state.currentIndex];
    el.currentCard.innerHTML = '';
    if (!card) {
      el.previewPosition.textContent = 'No eligible cards';
      el.prevCard.disabled = true;
      el.nextCard.disabled = true;
      el.warnings.hidden = true;
      return;
    }
    el.currentCard.innerHTML = card.rendered_html;
    renderQrCodes(el.currentCard, card);
    applyOrientation(card);
    scmsFitSchoolName(el.currentCard);
    var clippedFields = Array.prototype.slice.call(el.currentCard.querySelectorAll('.scms-card-value')).some(function (field) {
      return field.scrollWidth > field.clientWidth + 1;
    });
    if (clippedFields && card.warnings.indexOf('Some text is clipped by the selected template') === -1) {
      card.warnings.push('Some text is clipped by the selected template');
    }
    el.previewPosition.textContent = 'Card ' + (state.currentIndex + 1) + ' of ' + state.cards.length + ' · ' + card.name;
    el.prevCard.disabled = state.currentIndex <= 0;
    el.nextCard.disabled = state.currentIndex >= state.cards.length - 1;
    el.warnings.hidden = card.warnings.length === 0;
    el.warnings.innerHTML = '';
    if (card.warnings.length) {
      var heading = document.createElement('strong');
      heading.textContent = 'Review data:';
      el.warnings.appendChild(heading);
      el.warnings.appendChild(document.createTextNode(card.warnings.join(' · ')));
    }
    renderReviewList();
  }

  function updateOrientation() {
    state.orientation = el.orientation.value;
    var isPortrait = state.orientation === 'portrait';
    el.cardSize.textContent = isPortrait ? '53.98 × 85.60 mm' : '85.60 × 53.98 mm';
    applyOrientation(state.cards[state.currentIndex]);
    updateExportSummary();
  }

  async function previewBatch() {
    if (state.busy) return;
    setMessage('', false);
    var request = buildRequest();
    if (!request.template_id || selectedCount() < 1 || selectedCount() > 100) {
      setMessage('Choose a template and select between 1 and 100 people.', true);
      return;
    }
    setBusy(true, el.previewButton);
    el.previewButton.innerHTML = '<i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i> Preparing preview…';
    try {
      var result = await requestApi(Object.assign({ action: 'preview' }, request));
      if (!result.eligible_count) throw new Error('Every selected person already has an active card. No new cards can be previewed.');
      request.review_token = result.review_token;
      request.review_records = result.review_records;
      state.request = request;
      state.batchKey = null;
      state.saved = false;
      state.cards = result.cards;
      state.skipped = result.skipped;
      state.currentIndex = 0;
      var selectedTemplate = config.templates.find(function (template) { return Number(template.id) === request.template_id; });
      state.orientation = (selectedTemplate && selectedTemplate.orientation) || 'landscape';
      el.orientation.value = state.orientation;
      el.exportOrientation.value = state.orientation;
      updateOrientation();
      renderReviewList();
      showCurrentCard();
      setStep('preview');
    } catch (error) {
      setMessage(error.message, true);
    } finally {
      setBusy(false, el.previewButton);
      el.previewButton.innerHTML = '<i class="fa-solid fa-eye" aria-hidden="true"></i> Generate preview';
      updateSummary();
    }
  }

  function createBatchKey() {
    if (window.crypto && typeof window.crypto.randomUUID === 'function') return window.crypto.randomUUID();
    var bytes = new Uint8Array(16);
    window.crypto.getRandomValues(bytes);
    bytes[6] = (bytes[6] & 15) | 64;
    bytes[8] = (bytes[8] & 63) | 128;
    var hex = Array.from(bytes, function (byte) { return byte.toString(16).padStart(2, '0'); }).join('');
    return hex.slice(0, 8) + '-' + hex.slice(8, 12) + '-' + hex.slice(12, 16) + '-' + hex.slice(16, 20) + '-' + hex.slice(20);
  }

  async function saveBatch() {
    if (!state.request || state.busy) return;
    setMessage('', false);
    if (!state.batchKey) state.batchKey = createBatchKey();
    setBusy(true, el.saveButton);
    el.saveButton.innerHTML = '<i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i> Saving batch…';
    try {
      var result = await requestApi(Object.assign({
        action: 'save',
        batch_key: state.batchKey
      }, state.request));
      state.cards = result.cards.map(function (card) {
        card.name = card.person_name;
        card.warnings = card.warnings || [];
        return card;
      });
      state.saved = true;
      state.currentIndex = 0;
      el.resultTitle.textContent = result.already_saved ? 'Batch already saved' : 'Cards saved successfully';
      el.resultSummary.textContent = result.card_count + ' card' + (result.card_count === 1 ? '' : 's') +
        ' saved' + (result.skipped_count ? ' · ' + result.skipped_count + ' existing card' + (result.skipped_count === 1 ? '' : 's') + ' skipped' : '') + '.';
      el.batchReference.textContent = 'Batch #' + result.batch_id;
      updateExportSummary();
      setStep('export');
    } catch (error) {
      setMessage(error.message + ' You can retry without duplicating cards.', true);
    } finally {
      setBusy(false, el.saveButton);
      el.saveButton.innerHTML = '<i class="fa-solid fa-check" aria-hidden="true"></i> Save batch';
    }
  }

  function updateExportSummary() {
    if (!el.exportFormat) return;
    var isPng = el.exportFormat.value === 'png';
    var orientation = el.exportOrientation.value;
    var dimensions = orientation === 'portrait' ? '53.98 × 85.60 mm' : '85.60 × 53.98 mm';
    el.pdfLayoutField.hidden = isPng;
    el.paperSizeField.hidden = isPng || el.pdfLayout.value !== 'sheet';
    el.exportDimensions.textContent = dimensions;
    if (isPng) {
      el.exportCountLabel.textContent = 'PNG files in ZIP';
      el.exportCount.textContent = state.cards.length + ' file' + (state.cards.length === 1 ? '' : 's');
    } else if (el.pdfLayout.value === 'card') {
      el.exportCountLabel.textContent = 'PDF pages';
      el.exportCount.textContent = state.cards.length + ' page' + (state.cards.length === 1 ? '' : 's');
    } else {
      var isLetter = el.paperSize.value === 'letter';
      var pageWidth = isLetter ? 215.9 : 210;
      var pageHeight = isLetter ? 279.4 : 297;
      var cardWidth = orientation === 'portrait' ? 53.98 : 85.6;
      var cardHeight = orientation === 'portrait' ? 85.6 : 53.98;
      var gap = 4;
      var margin = 8;
      var columns = Math.max(1, Math.floor((pageWidth - margin * 2 + gap) / (cardWidth + gap)));
      var rows = Math.max(1, Math.floor((pageHeight - margin * 2 + gap) / (cardHeight + gap)));
      var pages = Math.ceil(state.cards.length / (columns * rows));
      el.exportCountLabel.textContent = 'Print-sheet pages';
      el.exportCount.textContent = pages + ' page' + (pages === 1 ? '' : 's') + ' · ' + state.cards.length + ' cards';
    }
    var name = (config.schoolName || 'school').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') || 'school';
    el.exportFilename.textContent = name + '-id-cards' + (isPng ? '.zip' : '.pdf');
    if (el.downloadButton) el.downloadButton.disabled = !config.canPrint || !state.saved || state.cards.length === 0;
  }

  function downloadBlob(blob, filename) {
    var url = URL.createObjectURL(blob);
    var link = document.createElement('a');
    link.href = url;
    link.download = filename;
    link.style.display = 'none';
    document.body.appendChild(link);
    link.click();
    link.remove();
    window.setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
  }

  function safeFilePart(value) {
    return String(value || 'card').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') || 'card';
  }

  async function captureCard(card, index, orientation) {
    el.renderSurface.innerHTML = '';
    var wrapper = document.createElement('div');
    wrapper.className = 'scms-card-print-wrapper';
    wrapper.innerHTML = card.rendered_html;
    renderQrCodes(wrapper, card);
    var node = wrapper.querySelector('.scms-card-print');
    if (!node) throw new Error('A card template could not be rendered for export.');
    applyCardOrientation(node, orientation);
    applyExportSafeColors(node);
    node.style.boxShadow = 'none';
    el.renderSurface.appendChild(wrapper);
    var images = Array.prototype.slice.call(wrapper.querySelectorAll('img'));
    await Promise.all(images.map(function (image) {
      if (image.complete) return Promise.resolve();
      return new Promise(function (resolve) {
        image.addEventListener('load', resolve, { once: true });
        image.addEventListener('error', resolve, { once: true });
      });
    }));
    if (document.fonts && document.fonts.ready) await document.fonts.ready;
    return window.html2canvas(node, {
      backgroundColor: '#ffffff',
      scale: 300 / 96,
      useCORS: true,
      allowTaint: false,
      logging: false
    }).then(function (canvas) {
      return {
        data: canvas.toDataURL('image/png'),
        filename: String(index + 1).padStart(3, '0') + '-' + safeFilePart(card.name) + '-' + safeFilePart(card.card_number) + '.png'
      };
    });
  }

  async function exportPng(cards, orientation) {
    if (!window.JSZip || !window.html2canvas) throw new Error('PNG export libraries failed to load. Check your connection and retry.');
    var zip = new window.JSZip();
    for (var index = 0; index < cards.length; index++) {
      var image = await captureCard(cards[index], index, orientation);
      zip.file(image.filename, image.data.split(',')[1], { base64: true });
    }
    var blob = await zip.generateAsync({ type: 'blob', compression: 'DEFLATE', compressionOptions: { level: 6 } });
    downloadBlob(blob, el.exportFilename.textContent);
  }

  async function exportPdf(cards, orientation) {
    if (!window.html2canvas || !window.jspdf || !window.jspdf.jsPDF) {
      throw new Error('PDF export libraries failed to load. Check your connection and retry.');
    }
    var pdfLayout = el.pdfLayout.value;
    var cardWidth = orientation === 'portrait' ? 53.98 : 85.6;
    var cardHeight = orientation === 'portrait' ? 85.6 : 53.98;
    var pdf;
    if (pdfLayout === 'card') {
      for (var index = 0; index < cards.length; index++) {
        var image = await captureCard(cards[index], index, orientation);
        if (!pdf) {
          pdf = new window.jspdf.jsPDF({
            orientation: orientation === 'portrait' ? 'portrait' : 'landscape',
            unit: 'mm',
            format: [cardWidth, cardHeight],
            compress: true
          });
        } else {
          pdf.addPage([cardWidth, cardHeight], orientation === 'portrait' ? 'portrait' : 'landscape');
        }
        pdf.addImage(image.data, 'PNG', 0, 0, cardWidth, cardHeight, undefined, 'FAST');
      }
    } else {
      var isLetter = el.paperSize.value === 'letter';
      pdf = new window.jspdf.jsPDF({ orientation: 'portrait', unit: 'mm', format: isLetter ? 'letter' : 'a4', compress: true });
      var pageWidth = isLetter ? 215.9 : 210;
      var pageHeight = isLetter ? 279.4 : 297;
      var margin = 8;
      var gap = 4;
      var columns = Math.max(1, Math.floor((pageWidth - margin * 2 + gap) / (cardWidth + gap)));
      var rows = Math.max(1, Math.floor((pageHeight - margin * 2 + gap) / (cardHeight + gap)));
      var perPage = columns * rows;
      var totalWidth = columns * cardWidth + (columns - 1) * gap;
      var totalHeight = rows * cardHeight + (rows - 1) * gap;
      var startX = (pageWidth - totalWidth) / 2;
      var startY = (pageHeight - totalHeight) / 2;
      for (var cardIndex = 0; cardIndex < cards.length; cardIndex++) {
        if (cardIndex > 0 && cardIndex % perPage === 0) pdf.addPage(isLetter ? 'letter' : 'a4', 'portrait');
        var png = await captureCard(cards[cardIndex], cardIndex, orientation);
        var position = cardIndex % perPage;
        var x = startX + (position % columns) * (cardWidth + gap);
        var y = startY + Math.floor(position / columns) * (cardHeight + gap);
        pdf.addImage(png.data, 'PNG', x, y, cardWidth, cardHeight, undefined, 'FAST');
      }
    }
    if (!pdf) throw new Error('There are no saved cards to export.');
    pdf.save(el.exportFilename.textContent);
  }

  async function downloadCards() {
    if (!config.canPrint) {
      setMessage('You do not have permission to export or print ID cards.', true);
      return;
    }
    if (!state.saved || !state.cards.length || state.busy) return;
    setMessage('', false);
    setBusy(true, el.downloadButton);
    el.downloadButton.innerHTML = '<i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i> Preparing download…';
    try {
      if (el.exportFormat.value === 'png') {
        await exportPng(state.cards, el.exportOrientation.value);
      } else {
        await exportPdf(state.cards, el.exportOrientation.value);
      }
      setMessage('Your card export is ready.', false);
    } catch (error) {
      setMessage(error.message, true);
    } finally {
      setBusy(false, el.downloadButton);
      el.downloadButton.innerHTML = '<i class="fa-solid fa-download" aria-hidden="true"></i> Download';
      updateExportSummary();
    }
  }

  var searchTimer;
  function filtersChanged() {
    state.page = 1;
    state.allMatching = false;
    loadPeople();
    updateSummary();
  }

  el.cardType.addEventListener('change', function () {
    state.cardType = el.cardType.value;
    state.page = 1;
    state.selectedIds.clear();
    state.allMatching = false;
    resetReview();
    cardTypeMetadata();
    loadTemplates();
    if (state.cardType === 'student') loadClasses();
    loadPeople();
    updateSummary();
  });
  el.sourceType.addEventListener('change', function () {
    state.staffSource = el.sourceType.value;
    state.page = 1;
    state.selectedIds.clear();
    state.allMatching = false;
    resetReview();
    cardTypeMetadata();
    loadPeople();
    updateSummary();
  });
  el.template.addEventListener('change', function () { resetReview(); updateSummary(); });
  [el.classFilter, el.departmentFilter].forEach(function (control) {
    control.addEventListener('change', filtersChanged);
  });
  [el.search, el.sectionFilter, el.roleFilter].forEach(function (control) {
    control.addEventListener('input', function () {
      window.clearTimeout(searchTimer);
      searchTimer = window.setTimeout(filtersChanged, 250);
    });
  });
  [el.issueDate, el.expiryDate].forEach(function (control) {
    control.addEventListener('change', resetReview);
  });

  el.peopleList.addEventListener('change', function (event) {
    var checkbox = event.target.closest('[data-person-id]');
    if (!checkbox || state.allMatching) return;
    var id = Number(checkbox.dataset.personId);
    if (checkbox.checked && state.selectedIds.size >= 100) {
      checkbox.checked = false;
      setMessage('A batch can contain at most 100 cards. Remove a selection before adding another.', true);
      return;
    }
    if (checkbox.checked) state.selectedIds.add(id);
    else state.selectedIds.delete(id);
    resetReview();
    updateSelectPageState();
    updateSummary();
  });
  el.selectPage.addEventListener('change', function () {
    var boxes = Array.prototype.slice.call(el.peopleList.querySelectorAll('[data-person-id]'));
    if (el.selectPage.checked) {
      var newIds = boxes.filter(function (box) { return !box.checked; });
      if (state.selectedIds.size + newIds.length > 100) {
        el.selectPage.checked = false;
        setMessage('Selecting this page would exceed the 100-card batch limit.', true);
        return;
      }
      newIds.forEach(function (box) {
        box.checked = true;
        state.selectedIds.add(Number(box.dataset.personId));
      });
    } else {
      boxes.forEach(function (box) {
        box.checked = false;
        state.selectedIds.delete(Number(box.dataset.personId));
      });
    }
    resetReview();
    updateSelectPageState();
    updateSummary();
  });
  el.selectMatching.addEventListener('click', function () {
    if (state.totalPeople > 100) {
      setMessage('More than 100 people match. Refine your filters before selecting all matching records.', true);
      return;
    }
    state.allMatching = true;
    state.selectedIds.clear();
    resetReview();
    loadPeople();
    updateSummary();
  });
  el.pagePrev.addEventListener('click', function () { if (state.page > 1) { state.page--; loadPeople(); } });
  el.pageNext.addEventListener('click', function () { if (state.page < state.pages) { state.page++; loadPeople(); } });
  el.previewButton.addEventListener('click', previewBatch);
  el.reviewItems.addEventListener('click', function (event) {
    var button = event.target.closest('[data-card-index]');
    if (!button) return;
    state.currentIndex = Number(button.dataset.cardIndex);
    showCurrentCard();
  });
  el.reviewSearch.addEventListener('input', renderReviewList);
  el.prevCard.addEventListener('click', function () { if (state.currentIndex > 0) { state.currentIndex--; showCurrentCard(); } });
  el.nextCard.addEventListener('click', function () { if (state.currentIndex < state.cards.length - 1) { state.currentIndex++; showCurrentCard(); } });
  el.orientation.addEventListener('change', updateOrientation);
  el.backSetup.addEventListener('click', function () { setStep('setup'); });
  el.saveButton.addEventListener('click', saveBatch);
  el.exportFormat.addEventListener('change', updateExportSummary);
  el.exportOrientation.addEventListener('change', updateExportSummary);
  el.pdfLayout.addEventListener('change', updateExportSummary);
  el.paperSize.addEventListener('change', updateExportSummary);
  el.downloadButton.addEventListener('click', downloadCards);

  fillFilters();
  cardTypeMetadata();
  loadTemplates();
  loadClasses();
  loadPeople();
})();

export function initStudentDataTable() {
  'use strict';

  const dashboard = document.querySelector('[data-students-dashboard]');
  const table = document.getElementById('studentsTable');
  const tableBody = document.getElementById('studentsTableBody');
  const searchForm = document.getElementById('students-search-form');
  const searchInput = document.querySelector('input[data-table-search]');
  const globalSearch = document.getElementById('students-global-search');
  const schoolSelect = document.querySelector('[data-school-select]');
  const schoolInput = searchForm?.querySelector('input[name="school_id"]');
  const classFilter = document.querySelector('[data-table-filter="class"]');
  const statusFilter = document.querySelector('[data-table-filter="status"]');
  const statusMessage = document.getElementById('students-load-status');
  const printButton = document.querySelector('[data-students-print]');
  const printSchoolName = document.querySelector('[data-print-school-name]');
  const printStudentCount = document.querySelector('[data-print-student-count]');
  const printDate = document.querySelector('[data-print-date]');

  if (!dashboard || !table || !tableBody || !searchForm || !statusMessage) {
    console.error('Student management page is missing required elements.');
    return;
  }

  const endpoint = dashboard.dataset.endpoint;
  const csrfToken = dashboard.dataset.csrfToken || '';
  const canEdit = dashboard.dataset.canEdit === 'true';
  const canDelete = dashboard.dataset.canDelete === 'true';
  let activeRequest = null;
  let debounceTimer = 0;

  function showStatus(message, isError) {
    statusMessage.textContent = message;
    statusMessage.classList.toggle('error', isError);
    statusMessage.hidden = message === '';
  }

  function createCell(className, text) {
    const cell = document.createElement('td');
    if (className) cell.className = className;
    cell.textContent = text;
    return cell;
  }

  function imagePathFor(value) {
    if (typeof value !== 'string') return 'assets/images/user-placeholder.svg';
    if (/^assets\/images\/[a-z0-9._-]+\.svg$/i.test(value)) return value;
    if (/^uploads\/student-profiles\/[a-f0-9]{32}\.(?:jpg|png|webp)$/i.test(value)) return value;
    return 'assets/images/user-placeholder.svg';
  }

  function createActions(student) {
    const cell = document.createElement('td');
    const actions = document.createElement('div');
    actions.className = 'row-actions';
    const query = new URLSearchParams({
      school_id: String(student.school_id),
      id: String(student.id)
    });
    const fullName = [student.first_name, student.last_name].filter(Boolean).join(' ');

    if (canEdit) {
      const editLink = document.createElement('a');
      editLink.className = 'action-button';
      editLink.href = 'edit_students.php?' + query.toString();
      editLink.setAttribute('aria-label', 'Edit ' + fullName);
      editLink.title = 'Edit student';
      const editIcon = document.createElement('i');
      editIcon.className = 'fa-solid fa-pen';
      editIcon.setAttribute('aria-hidden', 'true');
      editLink.appendChild(editIcon);
      actions.appendChild(editLink);
    }

    if (canDelete) {
      const form = document.createElement('form');
      form.method = 'post';
      form.action = 'students.php?' + new URLSearchParams({ school_id: String(student.school_id) }).toString();
      form.addEventListener('submit', function (event) {
        if (!window.confirm('Delete this student record?')) event.preventDefault();
      });

      [
        ['csrf_token', csrfToken],
        ['action', 'delete'],
        ['school_id', String(student.school_id)],
        ['student_id', String(student.id)]
      ].forEach(function (field) {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = field[0];
        input.value = field[1];
        form.appendChild(input);
      });

      const deleteButton = document.createElement('button');
      deleteButton.className = 'action-button action-delete';
      deleteButton.type = 'submit';
      deleteButton.setAttribute('aria-label', 'Delete ' + fullName);
      deleteButton.title = 'Delete student';
      const deleteIcon = document.createElement('i');
      deleteIcon.className = 'fa-solid fa-trash-can';
      deleteIcon.setAttribute('aria-hidden', 'true');
      deleteButton.appendChild(deleteIcon);
      form.appendChild(deleteButton);
      actions.appendChild(form);
    }

    cell.appendChild(actions);
    return cell;
  }

  function createRow(student, index) {
    const row = document.createElement('tr');
    row.dataset.className = String(student.class_name || '');
    row.dataset.status = String(student.status || '').toLowerCase();

    row.appendChild(createCell('row-number', String(index + 1)));

    const photoCell = document.createElement('td');
    const photo = document.createElement('img');
    photo.className = 'staff-photo';
    photo.src = imagePathFor(student.profile_image_path);
    photo.alt = '';
    photo.addEventListener('error', function () {
      photo.src = 'assets/images/user-placeholder.svg';
    }, { once: true });
    photoCell.appendChild(photo);
    row.appendChild(photoCell);

    const nameCell = document.createElement('td');
    nameCell.className = 'name-cell';
    const name = document.createElement('strong');
    name.textContent = [student.first_name, student.last_name].filter(Boolean).join(' ');
    const email = document.createElement('small');
    email.textContent = student.email || '-';
    nameCell.append(name, email);
    row.appendChild(nameCell);

    row.appendChild(createCell('employee-code', String(student.admission_number || '')));
    row.appendChild(createCell('', String(student.class_name || '')));
    row.appendChild(createCell('', student.section || '-'));
    row.appendChild(createCell('', String(student.school_name || '')));

    const statusCell = document.createElement('td');
    const statusPill = document.createElement('span');
    const status = String(student.status || 'unknown').toLowerCase();
    const allowedStatuses = ['active', 'inactive', 'transferred', 'graduated'];
    statusPill.className = 'pill ' + (allowedStatuses.includes(status) ? status : 'inactive');
    statusPill.textContent = status.charAt(0).toUpperCase() + status.slice(1);
    statusCell.appendChild(statusPill);
    row.appendChild(statusCell);
    row.appendChild(createActions(student));
    return row;
  }

  function updateClassOptions(classCounts) {
    if (!classFilter || !classCounts || typeof classCounts !== 'object' || Array.isArray(classCounts)) return;
    const selectedValue = classFilter.value;
    const options = [new Option('All Classes', '')];
    Object.keys(classCounts).forEach(function (className) {
      options.push(new Option(className, className));
    });
    classFilter.replaceChildren(...options);
    if (Object.prototype.hasOwnProperty.call(classCounts, selectedValue)) {
      classFilter.value = selectedValue;
    }
  }

  function applyFilters() {
    if (!tableBody) return;
    const classValue = classFilter ? classFilter.value : '';
    const statusValue = statusFilter ? statusFilter.value : '';
    let visibleCount = 0;
    tableBody.querySelectorAll('tr[data-class-name]').forEach(function (row) {
      const matchesClass = classValue === '' || row.dataset.className === classValue;
      const matchesStatus = statusValue === '' || row.dataset.status === statusValue;
      row.hidden = !matchesClass || !matchesStatus;
      if (!row.hidden) visibleCount++;
    });
    const count = document.querySelector('[data-student-result-count]');
    if (count) count.textContent = '(' + visibleCount + ')';
  }

  function renderStudents(payload) {
    if (!payload || payload.success !== true || !Array.isArray(payload.students)
      || !payload.summary || typeof payload.summary !== 'object'
      || !Number.isInteger(Number(payload.count)) || Number(payload.count) !== payload.students.length
      || typeof payload.school_name !== 'string'
      || !payload.class_counts || typeof payload.class_counts !== 'object' || Array.isArray(payload.class_counts)) {
      throw new Error('There is no student registered on this school please select another school.');
    }

    ['total', 'active', 'transferred', 'graduated'].forEach(function (key) {
      const value = Number(payload.summary[key]);
      if (!Number.isInteger(value) || value < 0) {
        throw new Error('The student summary response was invalid.');
      }
    });
    Object.values(payload.class_counts).forEach(function (value) {
      if (!Number.isInteger(Number(value)) || Number(value) < 0) {
        throw new Error('The class summary response was invalid.');
      }
    });
    payload.students.forEach(function (student) {
      if (!student || !Number.isInteger(Number(student.id)) || Number(student.id) < 1
        || !Number.isInteger(Number(student.school_id)) || Number(student.school_id) < 1
        || typeof student.first_name !== 'string' || typeof student.last_name !== 'string'
        || typeof student.admission_number !== 'string' || typeof student.class_name !== 'string'
        || typeof student.status !== 'string') {
        throw new Error('The student record response was invalid.');
      }
    });

    const fragment = document.createDocumentFragment();
    if (payload.students.length === 0) {
      const row = document.createElement('tr');
      const cell = createCell('empty-state', 'No students found for this school.');
      cell.colSpan = 9;
      row.appendChild(cell);
      fragment.appendChild(row);
    } else {
      payload.students.forEach(function (student, index) {
        fragment.appendChild(createRow(student, index));
      });
    }
    tableBody.replaceChildren(fragment);

    ['total', 'active', 'transferred', 'graduated'].forEach(function (key) {
      const value = Number(payload.summary[key]);
      const node = document.querySelector('[data-student-summary="' + key + '"]');
      if (node) node.textContent = new Intl.NumberFormat().format(value);
    });

    const count = document.querySelector('[data-student-result-count]');
    if (count) count.textContent = '(' + payload.count + ')';
    const schoolName = document.querySelector('[data-student-school-name]');
    if (schoolName) schoolName.textContent = String(payload.school_name || '');
    if (printSchoolName) printSchoolName.textContent = String(payload.school_name || '');
    updateClassOptions(payload.class_counts);
    applyFilters();
  }

  async function loadStudents() {
    if (activeRequest) activeRequest.abort();
    const controller = new AbortController();
    activeRequest = controller;

    const params = new URLSearchParams({
      school_id: schoolSelect ? schoolSelect.value : (schoolInput ? schoolInput.value : ''),
      search: searchInput ? searchInput.value.trim() : ''
    });
    showStatus('Loading student records…', false);

    try {
      const response = await fetch(endpoint + '?' + params.toString(), {
        method: 'GET',
        credentials: 'same-origin',
        cache: 'no-store',
        headers: { Accept: 'application/json' },
        signal: controller.signal
      });
      let payload;
      try {
        payload = await response.json();
      } catch {
        throw new Error('The server returned an invalid response.');
      }
      if (!response.ok) {
        throw new Error(payload.error || 'Student records could not be loaded.');
      }

      renderStudents(payload);
      showStatus('', false);
    } catch (error) {
      if (error instanceof DOMException && error.name === 'AbortError') return;
      showStatus(error instanceof Error ? error.message : 'Student records could not be loaded.', true);
    } finally {
      if (activeRequest === controller) activeRequest = null;
    }
  }

  function syncSearchInputs(source) {
    const value = source.value;
    [searchInput, globalSearch].forEach(function (input) {
      if (input && input !== source) input.value = value;
    });
  }

  function scheduleSearch(source) {
    syncSearchInputs(source);
    window.clearTimeout(debounceTimer);
    debounceTimer = window.setTimeout(loadStudents, 250);
  }

  if (searchForm) {
    searchForm.addEventListener('submit', function (event) {
      event.preventDefault();
      window.clearTimeout(debounceTimer);
      loadStudents();
    });
  }
  [searchInput, globalSearch].forEach(function (input) {
    if (input) input.addEventListener('input', function () {
      scheduleSearch(input);
    });
  });
  if (schoolSelect) schoolSelect.addEventListener('change', loadStudents);
  [classFilter, statusFilter].forEach(function (filter) {
    if (filter) filter.addEventListener('change', applyFilters);
  });
  if (printButton) {
    printButton.addEventListener('click', function () {
      window.print();
    });
  }
  window.addEventListener('beforeprint', function () {
    const visibleStudents = tableBody.querySelectorAll('tr[data-class-name]:not([hidden])');
    if (printStudentCount) printStudentCount.textContent = String(visibleStudents.length);
    if (printDate) {
      printDate.textContent = new Intl.DateTimeFormat(undefined, { dateStyle: 'long' }).format(new Date());
    }
  });

  loadStudents();
}

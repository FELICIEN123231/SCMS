(function () {
  const modal = document.getElementById('schoolModal');
  const form = document.getElementById('schoolForm');
  const formAction = document.getElementById('schoolFormAction');
  const formId = document.getElementById('schoolFormId');
  const modalTitle = document.getElementById('schoolModalTitle');
  const submitButton = document.getElementById('schoolSubmitButton');
  const nameInput = document.getElementById('schoolNameInput');
  const slugInput = document.getElementById('schoolSlugInput');
  const timezoneInput = document.getElementById('schoolTimezoneInput');
  const planInput = document.getElementById('schoolPlanInput');
  const statusInput = document.getElementById('schoolStatusInput');
  const maxStudentsInput = document.getElementById('schoolMaxStudentsInput');
  const maxStaffInput = document.getElementById('schoolMaxStaffInput');
  const searchInput = document.getElementById('schoolSearch');
  const globalSearch = document.getElementById('globalSearch');
  const statusFilter = document.getElementById('statusFilter');
  const planFilter = document.getElementById('planFilter');
  const sortFilter = document.getElementById('sortFilter');
  const rows = Array.from(document.querySelectorAll('[data-school-row]'));
  const tableBody = document.getElementById('schoolTableBody');
  const count = document.getElementById('schoolCount');
  const pageSummary = document.getElementById('schoolPageSummary');
  const pageNumber = document.getElementById('pageNumber');
  const previousPage = document.getElementById('previousPage');
  const nextPage = document.getElementById('nextPage');
  const emptyState = document.getElementById('schoolEmptyState');
  const pageSize = 7;
  let currentPage = 1;
  let filteredRows = rows.slice();

  function openCreateForm() {
    form.reset();
    formAction.value = 'create';
    formId.value = '';
    modalTitle.textContent = 'Add New School';
    submitButton.textContent = 'Create School';
    timezoneInput.value = 'UTC';
    maxStudentsInput.value = '500';
    maxStaffInput.value = '50';
    slugInput.dataset.edited = 'false';
    modal.showModal();
    nameInput.focus();
  }

  if (modal.dataset.reopen === 'true') {
    modal.showModal();
  }

  function openEditForm(row) {
    const school = JSON.parse(row.dataset.school || '{}');
    formAction.value = 'update';
    formId.value = String(school.id || '');
    nameInput.value = school.name || '';
    slugInput.value = school.slug || '';
    slugInput.dataset.edited = 'true';
    timezoneInput.value = school.timezone || 'UTC';
    planInput.value = school.plan || 'free';
    statusInput.value = school.status || 'active';
    maxStudentsInput.value = String(school.max_students ?? 0);
    maxStaffInput.value = String(school.max_staff ?? 0);
    modalTitle.textContent = 'Edit School';
    submitButton.textContent = 'Save Changes';
    modal.showModal();
    nameInput.focus();
  }

  function applyFilters() {
    const query = (searchInput.value || '').trim().toLocaleLowerCase();
    const status = statusFilter.value;
    const plan = planFilter.value;

    filteredRows = rows.filter(function (row) {
      return row.dataset.search.includes(query)
        && (status === 'all' || row.dataset.status === status)
        && (plan === 'all' || row.dataset.plan === plan);
    });

    if (sortFilter.value === 'recent') {
      filteredRows.sort(function (a, b) {
        return new Date(b.dataset.updated).getTime() - new Date(a.dataset.updated).getTime();
      });
    } else if (sortFilter.value === 'students') {
      filteredRows.sort(function (a, b) {
        return Number(b.dataset.students) - Number(a.dataset.students);
      });
    } else {
      filteredRows.sort(function (a, b) {
        return a.dataset.name.localeCompare(b.dataset.name);
      });
    }

    currentPage = 1;
    renderRows();
  }

  function renderRows() {
    const total = filteredRows.length;
    const pageCount = Math.max(1, Math.ceil(total / pageSize));
    currentPage = Math.min(currentPage, pageCount);
    const first = total === 0 ? 0 : (currentPage - 1) * pageSize;
    const visibleRows = new Set(filteredRows.slice(first, first + pageSize));

    rows.forEach(function (row) {
      row.hidden = !visibleRows.has(row);
    });
    filteredRows.forEach(function (row, index) {
      const indexCell = row.querySelector('.school-row-index');
      if (indexCell) {
        indexCell.textContent = String(index + 1);
      }
      tableBody.appendChild(row);
    });

    count.textContent = '(' + total.toLocaleString() + ')';
    pageSummary.textContent = total === 0
      ? 'Showing 0 schools'
      : 'Showing ' + (first + 1) + ' to ' + Math.min(first + pageSize, total) + ' of ' + total + ' schools';
    pageNumber.textContent = String(currentPage);
    previousPage.disabled = currentPage <= 1;
    nextPage.disabled = currentPage >= pageCount;
    emptyState.hidden = total !== 0;
  }

  document.querySelectorAll('[data-open-create]').forEach(function (button) {
    button.addEventListener('click', openCreateForm);
  });

  document.querySelectorAll('[data-edit-school]').forEach(function (button) {
    button.addEventListener('click', function () {
      openEditForm(button.closest('[data-school-row]'));
    });
  });

  document.querySelectorAll('[data-edit-selected]').forEach(function (button) {
    button.addEventListener('click', function () {
      const selectedRow = document.querySelector('[data-school-row][data-selected="true"]');
      if (selectedRow) {
        openEditForm(selectedRow);
      }
    });
  });

  document.querySelectorAll('[data-close-modal]').forEach(function (button) {
    button.addEventListener('click', function () {
      modal.close();
    });
  });

  document.querySelectorAll('.school-archive-form').forEach(function (archiveForm) {
    archiveForm.addEventListener('submit', function (event) {
      const schoolName = archiveForm.dataset.schoolName || 'this school';
      if (!window.confirm('Archive ' + schoolName + '? Its records will be retained.')) {
        event.preventDefault();
      }
    });
  });

  nameInput.addEventListener('input', function () {
    if (slugInput.dataset.edited === 'true') {
      return;
    }
    slugInput.value = nameInput.value
      .toLocaleLowerCase()
      .trim()
      .replace(/[^a-z0-9]+/g, '-')
      .replace(/^-|-$/g, '')
      .slice(0, 100);
  });
  slugInput.addEventListener('input', function () {
    slugInput.dataset.edited = 'true';
  });

  searchInput.addEventListener('input', applyFilters);
  globalSearch.addEventListener('input', function () {
    searchInput.value = globalSearch.value;
    applyFilters();
  });
  statusFilter.addEventListener('change', applyFilters);
  planFilter.addEventListener('change', applyFilters);
  sortFilter.addEventListener('change', applyFilters);
  previousPage.addEventListener('click', function () {
    if (currentPage > 1) {
      currentPage--;
      renderRows();
    }
  });
  nextPage.addEventListener('click', function () {
    if (currentPage < Math.ceil(filteredRows.length / pageSize)) {
      currentPage++;
      renderRows();
    }
  });

  const menuToggle = document.getElementById('schoolMenuToggle');
  const sidebar = document.getElementById('schoolSidebar');
  if (menuToggle && sidebar) {
    menuToggle.addEventListener('click', function () {
      const isOpen = sidebar.classList.toggle('is-open');
      menuToggle.setAttribute('aria-expanded', String(isOpen));
    });
  }

  renderRows();
})();

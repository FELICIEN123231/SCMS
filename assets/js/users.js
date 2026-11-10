/* users.js - User management page interactivity (SCMS) */

const scmsApp = {
  escape(text) {
    const element = document.createElement('div');
    element.textContent = text;
    return element.innerHTML;
  },

  showToast(message, type = 'success') {
    const toast = document.createElement('div');
    toast.className = `toast toast-${type}`;
    toast.setAttribute('role', 'alert');
    toast.setAttribute('aria-live', 'assertive');
    const icon = type === 'success' ? 'check-circle' : type === 'error' ? 'exclamation-circle' : 'info-circle';
    toast.innerHTML = `<i class="fa-solid fa-${icon}" aria-hidden="true"></i><span>${this.escape(message)}</span>`;
    document.body.appendChild(toast);

    // Force a reflow so the entrance animation can play.
    void toast.offsetHeight;

    setTimeout(() => {
      toast.style.opacity = '0';
      toast.style.transform = 'translateX(100%)';
      setTimeout(() => toast.remove(), 300);
    }, 4000);
  },

  setLoading(button, loading) {
    if (!button) {
      return;
    }
    if (loading) {
      button.classList.add('btn-loading');
      button.setAttribute('aria-busy', 'true');
      button.disabled = true;
    } else {
      button.classList.remove('btn-loading');
      button.removeAttribute('aria-busy');
      button.disabled = false;
    }
  },

  initProfileImagePreview(inputId, previewId, fileNameId) {
    const input = document.getElementById(inputId);
    const preview = document.getElementById(previewId);
    const fileName = document.getElementById(fileNameId);
    let activePreviewUrl = null;
    if (!input || !preview || !fileName) {
      return;
    }

    input.addEventListener('change', () => {
      const file = input.files && input.files[0];
      if (!file) {
        return;
      }
      if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type) || file.size > 5 * 1024 * 1024) {
        this.showToast('Choose a JPG, PNG, or WebP image no larger than 5 MB.', 'error');
        input.value = '';
        return;
      }

      if (activePreviewUrl) {
        URL.revokeObjectURL(activePreviewUrl);
      }
      activePreviewUrl = URL.createObjectURL(file);
      preview.src = activePreviewUrl;
      preview.alt = 'Selected profile photo preview';
      preview.classList.add('visible');
      fileName.textContent = file.name;
    });
  },

  openModal(id) {
    const element = document.getElementById(id);
    if (element) {
      element.classList.add('is-open');
    }
  },

  closeModal(id) {
    const element = document.getElementById(id);
    if (element) {
      element.classList.remove('is-open');
    }
  },

  init() {
    // Modal handling: close buttons, overlay click, and Escape key.
    document.querySelectorAll('.modal-close, [aria-label="Close"], [aria-label="Cancel"]').forEach((button) => {
      button.addEventListener('click', () => {
        const overlay = button.closest('.modal-overlay');
        if (overlay) {
          overlay.classList.remove('is-open');
        }
      });
    });

    document.querySelectorAll('.modal-overlay').forEach((overlay) => {
      overlay.addEventListener('click', (event) => {
        if (event.target === overlay) {
          overlay.classList.remove('is-open');
        }
      });
    });

    document.addEventListener('keydown', (event) => {
      if (event.key === 'Escape') {
        document.querySelectorAll('.modal-overlay.is-open').forEach((modal) => {
          modal.classList.remove('is-open');
        });
      }
    });

    // Enhanced data table: pagination, sorting, search, and filters.
    // Only initialize on pages that render the users directory table.
    if (typeof $ !== 'undefined' && $.fn.DataTable && $('#usersTable').length) {
      const table = $('#usersTable').DataTable({
        responsive: true,
        pageLength: 10,
        order: [[1, 'asc']],
        language: {
          search: '_INPUT_',
          searchPlaceholder: 'Search users...',
          emptyTable: 'No user accounts found.',
          zeroRecords: 'No matching users found.',
          info: 'Showing _START_ to _END_ of _TOTAL_ accounts',
          infoEmpty: 'Showing 0 to 0 of 0 accounts',
          paginate: {
            first: 'First',
            previous: 'Previous',
            next: 'Next',
            last: 'Last',
          },
        },
        columnDefs: [
          { orderable: false, searchable: false, targets: [0, 6] },
        ],
      });

      const searchInput = document.querySelector('[data-table-search]');
      if (searchInput) {
        searchInput.addEventListener('input', () => {
          table.search(searchInput.value).draw();
        });
      }

      document.querySelectorAll('[data-table-filter]').forEach((filter) => {
        filter.addEventListener('change', () => {
          const column = parseInt(filter.dataset.tableFilter, 10);
          table.column(column).search(filter.value).draw();
        });
      });
    }

    // Form submission loading state.
    const form = document.getElementById('userForm');
    const saveButton = form ? form.querySelector('button[type="submit"]') : null;
    if (form && saveButton) {
      form.addEventListener('submit', () => {
        this.setLoading(saveButton, true);
      });
    }

    // Delete confirmation modal.
    const deleteForm = document.getElementById('deleteForm');
    const deleteNameEl = document.getElementById('deleteUserName');
    const deleteIdInput = document.getElementById('deleteUserId');
    const deleteButton = document.getElementById('confirmDeleteBtn');

    document.querySelectorAll('[data-action="delete-user"]').forEach((button) => {
      button.addEventListener('click', (event) => {
        event.preventDefault();
        deleteIdInput.value = button.dataset.userId;
        deleteNameEl.textContent = this.escape(button.dataset.userName);
        this.openModal('confirmDeleteModal');
      });
    });

    if (deleteForm && deleteButton) {
      deleteForm.addEventListener('submit', () => {
        this.setLoading(deleteButton, true);
      });
    }

    // View account details modal.
    const viewEditLink = document.getElementById('viewUserEditLink');
    const viewFields = {
      name: 'viewUserName',
      username: 'viewUserUsername',
      email: 'viewUserEmail',
      role: 'viewUserRole',
      status: 'viewUserStatus',
      created: 'viewUserCreated',
    };

    document.querySelectorAll('[data-action="view-user"]').forEach((button) => {
      button.addEventListener('click', (event) => {
        event.preventDefault();
        document.getElementById(viewFields.name).textContent = this.escape(button.dataset.userName);
        document.getElementById(viewFields.username).textContent = '@' + this.escape(button.dataset.userUsername);
        document.getElementById(viewFields.email).textContent = this.escape(button.dataset.userEmail);
        document.getElementById(viewFields.role).textContent = this.escape(button.dataset.userRole);
        document.getElementById(viewFields.status).textContent = this.escape(button.dataset.userStatus);
        document.getElementById(viewFields.created).textContent = this.escape(button.dataset.userCreated);

        if (viewEditLink && button.dataset.userId) {
          viewEditLink.href = `users.php?edit=${button.dataset.userId}`;
        }

        this.openModal('viewUserModal');
      });
    });

    // "Add user" resets the form back to creation mode.
    const createButton = document.querySelector('[data-action="create-user"]');
    if (createButton && form && saveButton) {
      createButton.addEventListener('click', () => {
        form.reset();
        document.getElementById('userFormId').value = '';
        document.getElementById('userFormTitle').textContent = 'Create an account';
        saveButton.textContent = 'Create account';
        const passwordInput = document.querySelector('#passwordField input[name="password"]');
        if (passwordInput) {
          passwordInput.required = true;
        }
      });
    }
  },
};

document.addEventListener('DOMContentLoaded', () => {
  if (typeof scmsApp !== 'undefined') {
    scmsApp.init();
  }
});

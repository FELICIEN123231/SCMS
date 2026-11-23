function showToast(message, type = 'success') {
  const toast = document.createElement('div');
  toast.className = `toast-notification toast-${type}`;
  toast.innerHTML = `<i class="fas fa-${type === 'success' ? 'check-circle' : 'exclamation-circle'}"></i> ${message}`;
  document.body.appendChild(toast);
  setTimeout(() => toast.remove(), 4000);
}

document.addEventListener('DOMContentLoaded', function () {
  // Ensure jQuery is loaded before initializing DataTable
  if (typeof $ === 'undefined') {
    // Load jQuery from CDN if not present
    const script = document.createElement('script');
    script.src = 'https://code.jquery.com/jquery-3.6.0.min.js';
    script.async = true;
    script.onload = function () {
      initDataTables();
    };
    document.head.appendChild(script);
  } else {
    initDataTables();
  }
});

function initDataTables() {
  // Ensure DataTable is available
  if (typeof $.fn.DataTable === 'undefined') {
    // Load DataTable CSS and JS from CDN
    const link = document.createElement('link');
    link.rel = 'stylesheet';
    link.href = 'https://cdn.datatables.net/1.13.8/css/dataTables.bootstrap5.min.css';
    document.head.appendChild(link);

    const js = document.createElement('script');
    js.src = 'https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js';
    js.onload = function () {
      initDataTables(); // Retry initialization
    };
    document.head.appendChild(js);
    return;
  }

  // Initialize DataTable safely
  try {
    $('#staffTable').DataTable({
      responsive: false,
      pageLength: 10,
      order: [[2, 'asc']],
      language: {
        search: "_INPUT_",
        searchPlaceholder: "Search staff...",
        emptyTable: "No staff members found for this school.",
        zeroRecords: "No matching staff members found."
      },
      columnDefs: [{ orderable: false, targets: [0, 1, 10] }]
    });
  } catch (e) {
    showToast('Failed to initialize staff table: ' + e.message, 'error');
    console.error('DataTable initialization error:', e);
  }
});

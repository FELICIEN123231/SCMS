function showToast(message, type = 'success') {
  const toast = document.createElement('div');
  toast.className = `toast-notification toast-${type}`;
  toast.innerHTML = `<i class="fas fa-${type === 'success' ? 'check-circle' : 'exclamation-circle'}"></i> ${message}`;
  document.body.appendChild(toast);
  setTimeout(() => toast.remove(), 4000);
}

document.addEventListener('DOMContentLoaded', function() {
  if (typeof $ !== 'undefined' && $.fn.DataTable) {
    $('#staffTable').DataTable({
      responsive: true,
      pageLength: 10,
      order: [[2, 'asc']],
      language: {
        search: "_INPUT_",
        searchPlaceholder: "Search staff...",
        emptyTable: "No staff members found for this school.",
        zeroRecords: "No matching staff members found."
      },
      columnDefs: [{ orderable: false, targets: [0, 1, 8] }]
    });
  }
});

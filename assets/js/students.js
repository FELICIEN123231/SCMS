(function () {
  'use strict';

  if (typeof window.jQuery === 'undefined' || !window.jQuery.fn.DataTable) {
    return;
  }

  var table = window.jQuery('#studentsTable');
  if (!table.length) {
    return;
  }

  var dataTable = table.DataTable({
    responsive: true,
    pageLength: 10,
    order: [[2, 'asc']],
    language: {
      search: '_INPUT_',
      searchPlaceholder: 'Search students...',
      emptyTable: 'No students found for this school.',
      zeroRecords: 'No matching students found.'
    },
    columnDefs: [{ orderable: false, targets: [0, 1, 8] }]
  });

  document.querySelectorAll('[data-table-filter]').forEach(function (filter) {
    filter.addEventListener('change', function () {
      dataTable.column(Number(filter.dataset.tableFilter)).search(filter.value).draw();
    });
  });

  var searchInput = document.querySelector('[data-table-search]');
  if (searchInput) {
    searchInput.addEventListener('keydown', function (event) {
      if (event.key === 'Enter') {
        event.preventDefault();
      }
    });
    searchInput.addEventListener('input', function () {
      dataTable.search(searchInput.value).draw();
    });
  }
})();

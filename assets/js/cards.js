(function () {
  'use strict';

  // Modal helpers
  function openModal(id) {
    var modal = document.getElementById(id);
    if (modal) {
      modal.classList.add('is-open');
      document.body.classList.add('modal-open');
    }
  }

  function closeModal(modal) {
    if (!modal) return;
    modal.classList.remove('is-open');
    if (!document.querySelector('.modal-overlay.is-open')) {
      document.body.classList.remove('modal-open');
    }
  }

  document.addEventListener('click', function (e) {
    var openBtn = e.target.closest('[data-open-modal]');
    if (openBtn) {
      openModal(openBtn.getAttribute('data-open-modal'));
      return;
    }
    var closeBtn = e.target.closest('[data-close-modal]');
    if (closeBtn) {
      closeModal(closeBtn.closest('.modal-overlay'));
      return;
    }
    var overlay = e.target.classList.contains('modal-overlay') ? e.target : null;
    if (overlay) {
      closeModal(overlay);
    }
  });

  // Generate modal: filter templates by type and people by source
  var cardTypeSelect = document.getElementById('gen_card_type');
  var templateSelect = document.getElementById('gen_template');
  var sourceTypeSelect = document.getElementById('gen_source_type');
  var sourceSelect = document.getElementById('gen_source');

  if (cardTypeSelect && templateSelect) {
    cardTypeSelect.addEventListener('change', function () {
      var type = cardTypeSelect.value;
      Array.prototype.forEach.call(templateSelect.options, function (opt, idx) {
        if (idx === 0) {
          opt.hidden = false;
          return;
        }
        opt.hidden = opt.getAttribute('data-type') !== type;
      });
      templateSelect.value = '';
    });
  }

  if (sourceTypeSelect && sourceSelect && window.SCMS_CARD_DATA) {
    sourceTypeSelect.addEventListener('change', function () {
      var st = sourceTypeSelect.value;
      sourceSelect.innerHTML = '<option value="">Select person</option>';
      if (st === 'staff') {
        (window.SCMS_CARD_DATA.staff || []).forEach(function (p) {
          var opt = document.createElement('option');
          opt.value = p.id;
          opt.textContent = p.name + (p.code ? ' (' + p.code + ')' : '');
          sourceSelect.appendChild(opt);
        });
      } else if (st === 'student') {
        (window.SCMS_CARD_DATA.students || []).forEach(function (p) {
          var opt = document.createElement('option');
          opt.value = p.id;
          opt.textContent = p.name + (p.code ? ' (' + p.code + ')' : '');
          sourceSelect.appendChild(opt);
        });
      } else if (st === 'user') {
        (window.SCMS_CARD_DATA.users || []).forEach(function (p) {
          var opt = document.createElement('option');
          opt.value = p.id;
          opt.textContent = p.name + (p.code ? ' (' + p.code + ')' : '');
          sourceSelect.appendChild(opt);
        });
      }
    });
  }

  // Edit modal
  document.addEventListener('click', function (e) {
    var editBtn = e.target.closest('[data-edit-card]');
    if (!editBtn) return;
    try {
      var card = JSON.parse(editBtn.getAttribute('data-edit-card'));
      document.getElementById('edit_card_id').value = card.id || '';
      var statusSel = document.getElementById('edit_status');
      if (statusSel) statusSel.value = card.status || 'active';
      var tmplSel = document.getElementById('edit_template');
      if (tmplSel) tmplSel.value = card.template_id || '';
      var issueIn = document.getElementById('edit_issue');
      if (issueIn) issueIn.value = card.issue_date || '';
      var expIn = document.getElementById('edit_expiry');
      if (expIn) expIn.value = card.expiry_date || '';
      openModal('edit-card-modal');
    } catch (err) {
      console.error('Failed to parse card data', err);
    }
  });

  // Print/View card
  document.addEventListener('click', function (e) {
    var printBtn = e.target.closest('[data-print-card]');
    if (!printBtn) return;
    try {
      var data = JSON.parse(printBtn.getAttribute('data-print-card'));
      var card = data.card || {};
      var schoolName = data.school_name || window.SCMS_CARD_DATA.schoolName || '';
      var academicYear = data.academic_year || window.SCMS_CARD_DATA.academicYear || '';
      var photo = card.person_photo || (card.card_type === 'student' ? 'assets/images/user-placeholder.svg' : 'assets/images/staff-placeholder.svg');
      var deptRole = card.department ? card.department : (card.role ? card.role.replace(/_/g, ' ') : '-');
      var typeClass = card.card_type === 'staff' ? 'scms-card-staff' : 'scms-card-student';
      var typeLabel = card.card_type === 'staff' ? 'Staff Identification Card' : 'Student Identification Card';
      var codeLabel = card.card_type === 'staff' ? 'Employee ID' : 'Student ID';
      var extraLabel = card.card_type === 'staff' ? 'Department' : 'Email';
      var extraValue = card.card_type === 'staff' ? (card.department || '-') : (card.person_email || '-');

      var html = ''
        + '<div class="scms-card-print ' + typeClass + '">'
        + '  <div class="scms-card-band"></div>'
        + '  <div class="scms-card-body">'
        + '    <div class="scms-card-school">' + escapeHtml(schoolName) + '</div>'
        + '    <div class="scms-card-type">' + escapeHtml(typeLabel) + '</div>'
        + '    <div class="scms-card-photo-wrap"><img class="scms-card-photo" src="' + escapeAttr(photo) + '" alt="Card photo" onerror="this.src=\'assets/images/staff-placeholder.svg\';"></div>'
        + '    <div class="scms-card-details">'
        + '      <div class="scms-card-field"><span class="scms-card-label">Name</span><span class="scms-card-value">' + escapeHtml(card.person_name || '') + '</span></div>'
+ '      <div class="scms-card-field"><span class="scms-card-label">' + escapeHtml(codeLabel) + '</span><span class="scms-card-value">' + escapeHtml(card.person_code || '-') + '</span></div>'
  + '      <div class="scms-card-field"><span class="scms-card-label">Section</span><span class="scms-card-value">' + escapeHtml(card.card_type === 'student' ? (card.section || '-') : '-') + '</span></div>'
  + '      <div class="scms-card-field"><span class="scms-card-label">' + escapeHtml(extraLabel) + '</span><span class="scms-card-value">' + escapeHtml(extraValue) + '</span></div>'
        + '      <div class="scms-card-field"><span class="scms-card-label">' + (card.card_type === 'staff' ? 'Role' : 'Card Number') + '</span><span class="scms-card-value">' + escapeHtml(card.card_type === 'staff' ? deptRole : (card.card_number || '-')) + '</span></div>'
        + '    </div>'
        + '  </div>'
        + '  <div class="scms-card-foot">'
        + '    <div class="scms-card-number">' + escapeHtml(card.card_number || '') + '</div>'
        + '    <div class="scms-card-qr" id="scms-card-qr"></div>'
        + '    <div class="scms-card-valid">' + (card.card_type === 'staff' ? 'Valid until ' + escapeHtml(card.expiry_date || '-') : 'Academic Year ' + escapeHtml(academicYear)) + '</div>'
        + '  </div>'
        + '</div>';

      var area = document.getElementById('card-print-area');
      if (area) {
        area.innerHTML = data.rendered_html || html;
      }
      openModal('print-card-modal');
      // Render QR
      setTimeout(function(){
        var el = document.querySelector('#card-print-area .scms-card-qr');
        if (el && window.QRCode) {
          el.innerHTML = '';
          var qrSize = el.closest('.scms-card-portrait') ? 36 : (el.closest('.scms-card-id3') ? 128 : 60);
          var qrText = String(card.qr_payload || card.card_number || '');
          if (qrText && !qrText.startsWith('http://') && !qrText.startsWith('https://') && !qrText.startsWith('{')) {
            if (qrText.includes('verify.php') || qrText.startsWith('/')) {
              var basePath = window.location.pathname.substring(0, window.location.pathname.lastIndexOf('/') + 1);
              qrText = qrText.startsWith('/')
                ? window.location.origin + qrText
                : window.location.origin + basePath + qrText;
            }
          }
          new QRCode(el, { text: qrText, width: qrSize, height: qrSize });
        }
        scmsFitSchoolName();
      }, 50);
    } catch (err) {
      console.error('Failed to render card', err);
    }
  });

  function escapeHtml(str) {
    if (str === null || str === undefined) return '';
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  }

  function escapeAttr(str) {
    return escapeHtml(str).replace(/"/g, '&quot;');
  }

  // DataTables
  if (typeof $ !== 'undefined' && $.fn.DataTable) {
    var cardsTableEl = document.getElementById('cardsTable');
    if (cardsTableEl) {
      try {
        if ($.fn.DataTable.isDataTable(cardsTableEl)) {
          $(cardsTableEl).DataTable().destroy();
        }
        var thCount = cardsTableEl.querySelectorAll('thead tr th').length;
        var hasValidData = cardsTableEl.querySelectorAll('tbody tr:not([style*="display: none"])').length > 0;
        if (thCount > 0) {
          $(cardsTableEl).DataTable({
            responsive: true,
            pageLength: 10,
            order: [[0, 'asc']],
            autoWidth: false,
            language: {
              search: '_INPUT_',
              searchPlaceholder: 'Search cards...',
              emptyTable: 'No ID cards found.',
              zeroRecords: 'No matching cards found.'
            },
            columnDefs: [{ orderable: false, targets: [1, 9] }]
          });
        }
      } catch (e) {
        console.warn('DataTables init skipped:', e.message);
      }
    }
  }

// Search form submit on enter
var searchForm = document.getElementById('cards-search-form');
if (searchForm) {
  var searchInput = searchForm.querySelector('input[type="search"]');
  if (searchInput) {
    searchInput.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') {
        e.preventDefault();
        searchForm.submit();
      }
    });
  }
}

// Fit school name to its container width by shrinking font size
function scmsFitSchoolName() {
  document.querySelectorAll('.scms-card-school').forEach(function (el) {
    var container = el.closest('.scms-card-id1-title') || el.parentElement;
    if (!container) return;
    var maxWidth = container.clientWidth - 10;
    if (maxWidth <= 0) return;
    el.style.fontSize = '12px';
    el.style.transformOrigin = 'left center';
    while (el.scrollWidth > maxWidth && parseFloat(el.style.fontSize) > 6) {
      el.style.fontSize = (parseFloat(el.style.fontSize) - 0.5) + 'px';
    }
  });
}

// Apply fit after card is rendered into the print area
var area = document.getElementById('card-print-area');
if (area) {
  var observer = new MutationObserver(function () {
    scmsFitSchoolName();
  });
  observer.observe(area, { childList: true, subtree: true });
  scmsFitSchoolName();
}
})();

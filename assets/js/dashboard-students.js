(function () {
  'use strict';

  var panel = document.querySelector('[data-dashboard-students]');
  if (!panel) return;

  var endpoint = panel.dataset.endpoint;
  var list = panel.querySelector('#recentStudents');
  var status = panel.querySelector('#recentStudentsStatus');
  var searchInput = document.getElementById('dashboardSearch') || document.getElementById('platformSearch');
  var refreshInterval = 30000;
  var requestInProgress = false;
  var hasLoadedData = false;

  function setStatus(message) {
    status.textContent = message;
  }

  function createEmptyState(message) {
    var empty = document.createElement('div');
    empty.className = 'dashboard-student-state';
    empty.textContent = message;
    return empty;
  }

  function formatDate(value) {
    var date = new Date(value.replace(' ', 'T'));
    if (Number.isNaN(date.getTime())) return 'Date unavailable';
    return new Intl.DateTimeFormat(undefined, {
      dateStyle: 'medium',
      timeStyle: 'short'
    }).format(date);
  }

  function createStudentRow(student, index) {
    var row = document.createElement('a');
    row.className = 'dashboard-student-row';
    row.href = 'students.php?' + new URLSearchParams({ school_id: String(student.school_id) }).toString();
    row.dataset.search = [
      student.first_name,
      student.last_name,
      student.sdms_code,
      student.class_name,
      student.section,
      student.school_name
    ].join(' ');

    var avatar = document.createElement('span');
    avatar.className = 'dashboard-student-avatar';
    avatar.setAttribute('aria-hidden', 'true');
    avatar.textContent = ((student.first_name || '').charAt(0) + (student.last_name || '').charAt(0)).toUpperCase();
    avatar.style.setProperty('--student-avatar-index', String(index % 5));

    var details = document.createElement('span');
    details.className = 'dashboard-student-copy';

    var name = document.createElement('strong');
    name.textContent = [student.first_name, student.last_name].filter(Boolean).join(' ');

    var info = document.createElement('small');
    var classLabel = [student.class_name, student.section].filter(Boolean).join(' - ');
    info.textContent = [student.sdms_code, classLabel, student.school_name]
      .filter(Boolean)
      .join(' · ');

    var studentStatus = document.createElement('span');
    studentStatus.className = 'dashboard-student-status';
    studentStatus.textContent = student.status || 'Unknown';

    var date = document.createElement('time');
    date.className = 'dashboard-student-date';
    date.dateTime = student.updated_at;
    date.textContent = formatDate(student.updated_at);

    details.append(name, info, studentStatus);
    row.append(avatar, details, date);
    return row;
  }

  function renderStudents(students) {
    list.replaceChildren();
    if (students.length === 0) {
      list.appendChild(createEmptyState('No student records are available yet.'));
      return;
    }

    students.forEach(function (student, index) {
      list.appendChild(createStudentRow(student, index));
    });
    applySearch();
  }

  function applySearch() {
    var query = searchInput ? searchInput.value.trim().toLocaleLowerCase() : '';
    list.querySelectorAll('.dashboard-student-row').forEach(function (row) {
      row.hidden = !row.dataset.search.toLocaleLowerCase().includes(query);
    });
  }

  async function refreshStudents() {
    if (requestInProgress || document.visibilityState === 'hidden') return;
    requestInProgress = true;
    if (!hasLoadedData) setStatus('Loading recent student information…');

    try {
      var response = await fetch(endpoint, {
        method: 'GET',
        credentials: 'same-origin',
        cache: 'no-store',
        headers: { Accept: 'application/json' }
      });
      var payload = await response.json();
      if (!response.ok) {
        throw new Error(payload.error || 'Unable to load recent students.');
      }
      if (!payload || !Array.isArray(payload.students)) {
        throw new Error('The recent student response was invalid.');
      }

      renderStudents(payload.students);
      hasLoadedData = true;
      setStatus('Updated ' + new Intl.DateTimeFormat(undefined, {
        timeStyle: 'short'
      }).format(new Date()));
    } catch (error) {
      if (!hasLoadedData) {
        list.replaceChildren(createEmptyState('Recent student information could not be loaded.'));
      }
      setStatus(hasLoadedData
        ? 'Refresh failed; showing the last loaded data.'
        : (error instanceof Error ? error.message : 'Recent student information is unavailable.'));
    } finally {
      requestInProgress = false;
    }
  }

  refreshStudents();
  if (searchInput) searchInput.addEventListener('input', applySearch);
  window.setInterval(refreshStudents, refreshInterval);
  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'visible') refreshStudents();
  });
  window.addEventListener('focus', refreshStudents);
})();

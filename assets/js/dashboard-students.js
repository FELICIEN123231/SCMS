(function () {
  'use strict';

  var dashboard = document.querySelector('[data-dashboard-live]');
  if (!dashboard) return;

  var endpoint = dashboard.dataset.endpoint;
  var searchInput = document.getElementById('dashboardSearch') || document.getElementById('platformSearch');
  var refreshInterval = 30000;
  var requestInProgress = false;
  var hasLoadedData = false;

  function setStatus(id, message) {
    var status = document.getElementById(id);
    if (status) status.textContent = message;
  }

  function createEmptyState(message) {
    var empty = document.createElement('div');
    empty.className = 'dashboard-student-state';
    empty.textContent = message;
    return empty;
  }

  function formatDate(value) {
    var date = new Date(String(value).replace(' ', 'T'));
    if (Number.isNaN(date.getTime())) return 'Date unavailable';
    return new Intl.DateTimeFormat(undefined, {
      dateStyle: 'medium',
      timeStyle: 'short'
    }).format(date);
  }

  function createRecordRow(record, index, type) {
    var row = document.createElement('a');
    row.className = 'dashboard-student-row';
    var query = new URLSearchParams({ school_id: String(record.school_id) });
    row.href = (type === 'students' ? 'students.php?' : 'staff_management.php?') + query.toString();
    row.dataset.search = [
      record.first_name,
      record.last_name,
      record.school_name,
      type === 'students' ? record.sdms_code : record.employee_code,
      type === 'students' ? record.class_name : record.department,
      type === 'students' ? record.section : record.role,
      record.status,
      type === 'staff' ? record.email : '',
      type === 'staff' ? record.phone : ''
    ].filter(Boolean).join(' ');

    var avatar = document.createElement('span');
    avatar.className = 'dashboard-student-avatar';
    avatar.setAttribute('aria-hidden', 'true');
    avatar.textContent = ((record.first_name || '').charAt(0) + (record.last_name || '').charAt(0)).toUpperCase();
    avatar.style.setProperty('--student-avatar-index', String(index % 5));

    var details = document.createElement('span');
    details.className = 'dashboard-student-copy';

    var name = document.createElement('strong');
    name.textContent = [record.first_name, record.last_name].filter(Boolean).join(' ');

    var info = document.createElement('small');
    var subLabel = type === 'students'
      ? [record.class_name, record.section].filter(Boolean).join(' - ')
      : [record.role, record.department].filter(Boolean).join(' - ');
    var identifier = type === 'students' ? record.sdms_code : record.employee_code;
    info.textContent = [identifier, subLabel, record.school_name]
      .filter(Boolean)
      .join(' · ');

    var contact = null;
    if (type === 'staff' && (record.email || record.phone)) {
      contact = document.createElement('small');
      contact.className = 'dashboard-student-contact';
      contact.textContent = [record.email, record.phone].filter(Boolean).join(' · ');
    }

    var recordStatus = document.createElement('span');
    recordStatus.className = 'dashboard-student-status';
    recordStatus.textContent = record.status || 'Unknown';

    var date = document.createElement('time');
    date.className = 'dashboard-student-date';
    date.dateTime = record.updated_at;
    date.textContent = formatDate(record.updated_at);

    details.append(name, info);
    if (contact) details.appendChild(contact);
    details.appendChild(recordStatus);
    row.append(avatar, details, date);
    return row;
  }

  function applySearch() {
    var query = searchInput ? searchInput.value.trim().toLocaleLowerCase() : '';
    document.querySelectorAll('.dashboard-student-row').forEach(function (row) {
      row.hidden = !row.dataset.search.toLocaleLowerCase().includes(query);
    });
  }

  function renderRecords(type, records) {
    var list = document.getElementById(type === 'students' ? 'recentStudents' : 'recentStaff');
    if (!list) return;

    list.replaceChildren();
    if (records.length === 0) {
      list.appendChild(createEmptyState('No ' + type + ' records are available yet.'));
      return;
    }

    records.forEach(function (record, index) {
      list.appendChild(createRecordRow(record, index, type));
    });
    applySearch();
  }

  function toMonthlyValues(rows) {
    if (!Array.isArray(rows)) throw new Error('The registration trend response was invalid.');
    var values = new Array(12).fill(0);
    rows.forEach(function (row) {
      var month = Number(row.month);
      var total = Number(row.total);
      if (!Number.isInteger(month) || month < 1 || month > 12 || !Number.isFinite(total) || total < 0) {
        throw new Error('The registration trend response was invalid.');
      }
      values[month - 1] = total;
    });
    return values;
  }

  function drawTrend(trends) {
    var studentPath = document.getElementById('dashboardTrendStudents');
    var staffPath = document.getElementById('dashboardTrendStaff');
    if (!studentPath || !staffPath || !trends) return;

    var students = trends.students === null ? null : toMonthlyValues(trends.students);
    var staff = trends.staff === null ? null : toMonthlyValues(trends.staff);
    var highest = Math.max(0, ...(students || []), ...(staff || []));
    var scale = highest === 0 ? 1 : Math.ceil(highest / 4) * 4;

    function pathFor(values) {
      return values.map(function (value, index) {
        var x = 30 + index * (480 / 11);
        var y = 154 - (value / scale) * 144;
        return (index === 0 ? 'M' : 'L') + x.toFixed(1) + ' ' + y.toFixed(1);
      }).join(' ');
    }

    studentPath.style.display = students === null ? 'none' : '';
    staffPath.style.display = staff === null ? 'none' : '';
    studentPath.setAttribute('d', students ? pathFor(students) : '');
    staffPath.setAttribute('d', staff ? pathFor(staff) : '');

    var fill = document.getElementById('dashboardTrendFill');
    if (fill) {
      fill.style.display = students === null ? 'none' : '';
      fill.setAttribute('d', students
        ? pathFor(students) + ' L510 154 L30 154 Z'
        : '');
    }

    document.querySelectorAll('[data-trend-tick]').forEach(function (tick) {
      var percentage = Number(tick.dataset.trendTick);
      tick.textContent = String(highest === 0 ? 0 : Math.round(scale * percentage / 100));
    });
    document.querySelectorAll('[data-trend-legend]').forEach(function (legend) {
      legend.hidden = trends[legend.dataset.trendLegend] === null;
    });
  }

  function updateMetrics(metrics) {
    ['students', 'staff'].forEach(function (type) {
      var value = metrics[type];
      if (!value) return;
      var total = Number(value.total);
      var active = Number(value.active);
      if (!Number.isInteger(total) || total < 0 || !Number.isInteger(active) || active < 0) {
        throw new Error('The dashboard metric response was invalid.');
      }
      document.querySelectorAll('[data-dashboard-metric="' + type + '-total"]').forEach(function (node) {
        node.textContent = new Intl.NumberFormat().format(total);
      });
      document.querySelectorAll('[data-dashboard-metric="' + type + '-active"]').forEach(function (node) {
        node.textContent = new Intl.NumberFormat().format(active) + ' active';
      });
    });
  }

  function updatePlatformSchools(schools) {
    if (!Array.isArray(schools)) return;
    var countsById = new Map();
    var maximum = 0;
    var maximumStudents = 0;
    schools.forEach(function (school) {
      var id = String(school.id);
      var students = Number(school.students);
      var staff = Number(school.staff);
      if (!Number.isFinite(students) || students < 0 || !Number.isFinite(staff) || staff < 0) {
        throw new Error('The school metrics response was invalid.');
      }
      countsById.set(id, { students: students, staff: staff });
      maximum = Math.max(maximum, students, staff);
      maximumStudents = Math.max(maximumStudents, students);
    });

    document.querySelectorAll('[data-school-id]').forEach(function (node) {
      var counts = countsById.get(node.dataset.schoolId);
      if (!counts) return;
      node.querySelectorAll('[data-platform-school-metric]').forEach(function (metric) {
        var value = counts[metric.dataset.platformSchoolMetric];
        if (typeof value === 'number') metric.textContent = new Intl.NumberFormat().format(value);
      });
      node.querySelectorAll('[data-dashboard-bar]').forEach(function (bar) {
        var value = counts[bar.dataset.dashboardBar];
        bar.style.height = Math.max(1, Math.round((value / Math.max(1, maximum)) * 100)) + '%';
      });
      node.querySelectorAll('[data-dashboard-distribution]').forEach(function (bar) {
        bar.style.width = Math.max(2, Math.round((counts.students / Math.max(1, maximumStudents)) * 100)) + '%';
      });
    });
  }

  async function refreshDashboard() {
    if (requestInProgress || document.visibilityState === 'hidden') return;
    requestInProgress = true;
    if (!hasLoadedData) {
      setStatus('recentStudentsStatus', 'Loading recent student information…');
      setStatus('recentStaffStatus', 'Loading recent staff information…');
    }

    try {
      var response = await fetch(endpoint, {
        method: 'GET',
        credentials: 'same-origin',
        cache: 'no-store',
        headers: { Accept: 'application/json' }
      });
      var payload = await response.json();
      if (!response.ok) {
        throw new Error(payload.error || 'Unable to load dashboard information.');
      }
      if (!payload || !payload.metrics || !payload.trends) {
        throw new Error('The dashboard response was invalid.');
      }
      if (document.getElementById('recentStudents') && !Array.isArray(payload.students)) {
        throw new Error('The recent student response was invalid.');
      }
      if (document.getElementById('recentStaff') && !Array.isArray(payload.staff)) {
        throw new Error('The recent staff response was invalid.');
      }
      if (Array.isArray(payload.staff)) {
        payload.staff.forEach(function (record) {
          if (!record || typeof record.email !== 'string' || typeof record.phone !== 'string') {
            throw new Error('The staff contact response was invalid.');
          }
        });
      }
      var generatedAt = new Date(payload.generated_at);
      if (Number.isNaN(generatedAt.getTime())) {
        throw new Error('The dashboard response timestamp was invalid.');
      }

      updateMetrics(payload.metrics);
      if (Array.isArray(payload.students)) renderRecords('students', payload.students);
      if (Array.isArray(payload.staff)) renderRecords('staff', payload.staff);
      drawTrend(payload.trends);
      if (payload.schools) updatePlatformSchools(payload.schools);
      hasLoadedData = true;

      var updatedAt = new Intl.DateTimeFormat(undefined, { timeStyle: 'short' }).format(generatedAt);
      setStatus('recentStudentsStatus', 'Updated ' + updatedAt);
      setStatus('recentStaffStatus', 'Updated ' + updatedAt);
      setStatus('dashboardRegistrationStatus', 'Updated ' + updatedAt);
    } catch (error) {
      if (!hasLoadedData) {
        ['recentStudents', 'recentStaff'].forEach(function (id) {
          var list = document.getElementById(id);
          if (list) list.replaceChildren(createEmptyState('Dashboard information could not be loaded.'));
        });
      }
      var message = hasLoadedData
        ? 'Refresh failed; showing the last loaded data.'
        : (error instanceof Error ? error.message : 'Dashboard information is unavailable.');
      setStatus('recentStudentsStatus', message);
      setStatus('recentStaffStatus', message);
      setStatus('dashboardRegistrationStatus', message);
    } finally {
      requestInProgress = false;
    }
  }

  refreshDashboard();
  if (searchInput) searchInput.addEventListener('input', applySearch);
  window.setInterval(refreshDashboard, refreshInterval);
  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'visible') refreshDashboard();
  });
  window.addEventListener('focus', refreshDashboard);
})();

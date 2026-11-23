(function () {
  'use strict';

  var dashboard = document.querySelector('[data-dashboard-live]');
  if (!dashboard) return;

  var endpoint = dashboard.dataset.endpoint || 'api/dashboard_data.php';
  var sseEndpoint = dashboard.dataset.sseEndpoint || 'api/dashboard_stream.php';
  var searchInput = document.getElementById('dashboardSearch') || document.getElementById('platformSearch');

  var state = {
    metrics: null,
    trends: null,
    cards: null,
    schools: null,
    platform_stats: null,
    pipeline: null,
    recent_activities: null,
    students: null,
    staff: null,
    generatedAt: null,
    isLive: false,
    isSyncing: false,
    filters: {
      academicYear: null,
      schoolId: 'all'
    }
  };

  var debounceTimer = null;
  var pollingTimer = null;
  var eventSource = null;
  var broadcastChannel = null;
  var isLeader = false;
  var reconnectAttempts = 0;
  var hasLoadedInitial = false;
  var lastEventTime = Date.now();

  // Initialize BroadcastChannel if supported for multi-tab coordination
  if (typeof window.BroadcastChannel === 'function') {
    try {
      broadcastChannel = new BroadcastChannel('scms_dashboard_realtime_sync');
      broadcastChannel.onmessage = function (ev) {
        if (!ev || !ev.data) return;
        var msg = ev.data;
        if (msg.type === 'invalidation') {
          scheduleFetch(200);
        } else if (msg.type === 'leader_ping') {
          if (msg.tabId === currentTabId) return; // own echo
          if (isLeader) {
            // We are already leader — reply with our tabId so the sender can compare
            broadcastChannel.postMessage({ type: 'leader_ack', tabId: currentTabId });
            // Tie-break: highest numeric suffix wins, so keep only the lowest tabId
            if (msg.tabId < currentTabId) {
              resignLeadership();
            }
          }
        } else if (msg.type === 'leader_ack') {
          // We sent leader_ping and another tab acknowledged it is also leading
          if (msg.tabId === currentTabId) return;
          // The responding tab already holds the SSE; resign if it has a lower tabId
          if (isLeader && msg.tabId < currentTabId) {
            resignLeadership();
          }
        } else if (msg.type === 'leader_resign') {
          // The previous leader left; attempt to take over
          attemptLeadership();
        }
      };
    } catch (e) {
      broadcastChannel = null;
    }
  }

  var currentTabId = 'tab_' + Math.random().toString(36).slice(2) + '_' + Date.now();

  function setStatus(id, message) {
    var status = document.getElementById(id);
    if (status) status.textContent = message;
  }

  function updateLiveBadge(mode, label) {
    var badges = document.querySelectorAll('[data-dashboard-live-badge]');
    badges.forEach(function (badge) {
      var dot = badge.querySelector('.dashboard-live-dot');
      var text = badge.querySelector('span');
      if (dot) {
        dot.className = 'dashboard-live-dot' + (mode === 'live' ? '' : ' is-offline');
      }
      if (text) {
        text.textContent = label || (mode === 'live' ? 'Live' : 'Syncing');
      }
      badge.setAttribute('title', 'Real-time sync: ' + (label || mode));
    });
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

  function applySearch() {
    var query = searchInput ? searchInput.value.trim().toLocaleLowerCase() : '';
    document.querySelectorAll('.dashboard-student-row').forEach(function (row) {
      var searchData = row.dataset.search || '';
      row.hidden = query.length > 0 && !searchData.toLocaleLowerCase().includes(query);
    });
    document.querySelectorAll('#recentAccounts .scms-activity-row').forEach(function (row) {
      var searchData = row.dataset.search || '';
      row.hidden = query.length > 0 && !searchData.toLocaleLowerCase().includes(query);
    });
  }

  function createRecordRow(record, index, type) {
    var row = document.createElement('a');
    row.className = 'dashboard-student-row';
    row.dataset.recordId = String(record.id);
    row.dataset.updatedAt = String(record.updated_at);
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
    info.textContent = [identifier, subLabel, record.school_name].filter(Boolean).join(' · ');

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

  /**
   * Reconciles records into a list with smooth DOM diffing.
   */
  function renderRecords(type, records) {
    var list = document.getElementById(type === 'students' ? 'recentStudents' : 'recentStaff');
    if (!list) return;

    if (!records || records.length === 0) {
      list.replaceChildren(createEmptyState('No ' + type + ' records are available yet.'));
      return;
    }

    // Check if the list currently has an empty state placeholder
    if (list.querySelector('.dashboard-student-state')) {
      list.replaceChildren();
    }

    var existingRows = new Map();
    list.querySelectorAll('.dashboard-student-row').forEach(function (row) {
      if (row.dataset.recordId) {
        existingRows.set(row.dataset.recordId, row);
      }
    });

    var fragment = document.createDocumentFragment();
    var hasNewRows = false;

    records.forEach(function (record, index) {
      var idStr = String(record.id);
      var existing = existingRows.get(idStr);

      if (existing) {
        // If updated_at changed, update timestamp and status
        if (existing.dataset.updatedAt !== String(record.updated_at)) {
          existing.dataset.updatedAt = String(record.updated_at);
          var timeNode = existing.querySelector('.dashboard-student-date');
          if (timeNode) {
            timeNode.dateTime = record.updated_at;
            timeNode.textContent = formatDate(record.updated_at);
          }
          var statusNode = existing.querySelector('.dashboard-student-status');
          if (statusNode) statusNode.textContent = record.status || 'Unknown';
          existing.classList.add('dashboard-row-fresh');
          setTimeout(function () { existing.classList.remove('dashboard-row-fresh'); }, 2000);
        }
        fragment.appendChild(existing);
        existingRows.delete(idStr);
      } else {
        // Brand new row
        var newRow = createRecordRow(record, index, type);
        if (hasLoadedInitial) {
          newRow.classList.add('dashboard-row-fresh');
          setTimeout(function () { newRow.classList.remove('dashboard-row-fresh'); }, 2000);
        }
        fragment.appendChild(newRow);
        hasNewRows = true;
      }
    });

    // Remove any rows that are no longer in the top 8
    existingRows.forEach(function (row) {
      row.remove();
    });

    list.replaceChildren(fragment);
    applySearch();
  }

  function createCardRow(card, index) {
    var row = document.createElement('a');
    row.className = 'dashboard-student-row dashboard-card-row';
    row.dataset.cardId = String(card.id);
    row.dataset.cardStatus = String(card.status);
    row.href = 'cards.php?' + new URLSearchParams({
      school_id: String(card.school_id),
      search: String(card.card_number || '')
    }).toString();
    row.dataset.search = [
      card.person_name, card.person_code, card.card_number, card.card_type,
      card.status, card.school_name, card.expiry_date
    ].filter(Boolean).join(' ');

    var avatar = document.createElement('span');
    avatar.className = 'dashboard-student-avatar';
    avatar.setAttribute('aria-hidden', 'true');
    avatar.textContent = card.card_type === 'student' ? 'S' : 'T';
    avatar.style.setProperty('--student-avatar-index', String(index % 5));

    var details = document.createElement('span');
    details.className = 'dashboard-student-copy';
    var name = document.createElement('strong');
    name.textContent = card.person_name || 'Unnamed cardholder';
    var info = document.createElement('small');
    info.textContent = [
      card.card_number,
      card.card_type === 'student' ? 'Student card' : 'Staff card',
      card.school_name
    ].filter(Boolean).join(' · ');
    var status = document.createElement('span');
    var cardStatus = ['active', 'expired', 'revoked'].includes(card.status) ? card.status : 'unknown';
    status.className = 'dashboard-student-status is-' + cardStatus;
    status.textContent = cardStatus + (card.expiry_date ? ' · expires ' + card.expiry_date : '');

    var date = document.createElement('time');
    date.className = 'dashboard-student-date';
    date.dateTime = card.created_at;
    date.textContent = formatDate(card.created_at);

    details.append(name, info, status);
    row.append(avatar, details, date);
    return row;
  }

  function renderCards(cards) {
    var list = document.getElementById('recentCards');
    if (!list) return;

    if (!cards || cards.length === 0) {
      list.replaceChildren(createEmptyState('No ID cards have been issued yet.'));
      return;
    }

    if (list.querySelector('.dashboard-student-state')) {
      list.replaceChildren();
    }

    var existingRows = new Map();
    list.querySelectorAll('.dashboard-student-row').forEach(function (row) {
      if (row.dataset.cardId) {
        existingRows.set(row.dataset.cardId, row);
      }
    });

    var fragment = document.createDocumentFragment();
    cards.forEach(function (card, index) {
      var idStr = String(card.id);
      var existing = existingRows.get(idStr);

      if (existing) {
        if (existing.dataset.cardStatus !== String(card.status)) {
          existing.dataset.cardStatus = String(card.status);
          var statusNode = existing.querySelector('.dashboard-student-status');
          if (statusNode) {
            var cardStatus = ['active', 'expired', 'revoked'].includes(card.status) ? card.status : 'unknown';
            statusNode.className = 'dashboard-student-status is-' + cardStatus;
            statusNode.textContent = cardStatus + (card.expiry_date ? ' · expires ' + card.expiry_date : '');
          }
        }
        fragment.appendChild(existing);
        existingRows.delete(idStr);
      } else {
        var newRow = createCardRow(card, index);
        if (hasLoadedInitial) {
          newRow.classList.add('dashboard-row-fresh');
          setTimeout(function () { newRow.classList.remove('dashboard-row-fresh'); }, 2000);
        }
        fragment.appendChild(newRow);
      }
    });

    existingRows.forEach(function (row) {
      row.remove();
    });

    list.replaceChildren(fragment);
    applySearch();
  }

  function updateCardMetrics(cards) {
    if (!cards || !cards.metrics) return;
    var metrics = cards.metrics;
    ['total', 'active', 'expired', 'revoked', 'student', 'staff'].forEach(function (key) {
      var value = Number(metrics[key]);
      if (Number.isFinite(value) && value >= 0) {
        if (key === 'total') {
          document.querySelectorAll('[data-dashboard-card-total]').forEach(function (node) {
            node.textContent = new Intl.NumberFormat().format(value);
          });
        } else {
          document.querySelectorAll('[data-dashboard-card-status="' + key + '"]').forEach(function (node) {
            node.textContent = new Intl.NumberFormat().format(value);
          });
        }
      }
    });

    document.querySelectorAll('[data-dashboard-card-active-note]').forEach(function (node) {
      node.textContent = new Intl.NumberFormat().format(Number(metrics.active)) + ' active';
    });

    var donuts = document.querySelectorAll('[data-dashboard-card-donut]');
    donuts.forEach(function (donut) {
      var total = Number(metrics.total);
      var activeEnd = total ? (Number(metrics.active) / total) * 100 : 0;
      var expiredEnd = activeEnd + (total ? (Number(metrics.expired) / total) * 100 : 0);
      donut.classList.toggle('is-empty', total === 0);
      donut.classList.toggle('scms-donut-unavailable', total === 0);
      donut.style.background = total
        ? 'conic-gradient(#0bad73 0 ' + activeEnd + '%, #ff9b12 ' + activeEnd + '% ' + expiredEnd + '%, #f13e4d ' + expiredEnd + '% 100%)'
        : '';
      donut.setAttribute('aria-label', total + ' cards: ' + metrics.active + ' active, ' +
        metrics.expired + ' expired, ' + metrics.revoked + ' revoked');
    });

    document.querySelectorAll('[data-dashboard-card-empty]').forEach(function (node) {
      node.hidden = Number(metrics.total) > 0;
    });
  }

  function renderCardTrend(rows) {
    var container = document.getElementById('platformCardTrend');
    if (!container || !Array.isArray(rows)) return;

    var titleNode = document.getElementById('platformCardTrendTitle');
    if (titleNode && state.filters.academicYear) {
      titleNode.textContent = 'Card Issuance Trend (' + state.filters.academicYear + ')';
    }

    var months = new Map();
    rows.forEach(function (row) {
      var total = Number(row.total);
      if (typeof row.month === 'string' && ['student', 'staff'].includes(row.card_type) && Number.isFinite(total)) {
        if (!months.has(row.month)) months.set(row.month, { student: 0, staff: 0 });
        months.get(row.month)[row.card_type] = total;
      }
    });

    var ordered;
    if (state.filters.academicYear) {
      var match = state.filters.academicYear.match(/^(\d{4})\s*(?:-\s*(\d{4}))?$/);
      if (match) {
        var startY = parseInt(match[1], 10);
        var endY = match[2] ? parseInt(match[2], 10) : startY + 1;
        var academicMonths = [
          startY + '-08', startY + '-09', startY + '-10', startY + '-11', startY + '-12',
          endY + '-01', endY + '-02', endY + '-03', endY + '-04', endY + '-05', endY + '-06', endY + '-07'
        ];
        academicMonths.forEach(function (mKey) {
          if (!months.has(mKey)) months.set(mKey, { student: 0, staff: 0 });
        });
        ordered = academicMonths.map(function (mKey) {
          return [mKey, months.get(mKey)];
        });
      }
    }

    if (!ordered) {
      var current = new Date();
      for (var offset = 5; offset >= 0; offset--) {
        var monthDate = new Date(current.getFullYear(), current.getMonth() - offset, 1);
        var key = monthDate.getFullYear() + '-' + String(monthDate.getMonth() + 1).padStart(2, '0');
        if (!months.has(key)) months.set(key, { student: 0, staff: 0 });
      }
      ordered = Array.from(months.entries()).sort(function (a, b) {
        return a[0].localeCompare(b[0]);
      }).slice(-6);
    }

    var maximum = Math.max(1, ...ordered.map(function (entry) {
      return entry[1].student + entry[1].staff;
    }));

    var bars = document.createElement('div');
    bars.className = 'platform-trend-bars';
    bars.style.gridTemplateColumns = 'repeat(' + ordered.length + ', minmax(0, 1fr))';
    ordered.forEach(function (entry) {
      // Parse YYYY-MM using local Date constructor to avoid UTC midnight offset shifting the month
      var parts = entry[0].split('-');
      var date = new Date(parseInt(parts[0], 10), parseInt(parts[1], 10) - 1, 1);
      var group = document.createElement('div');
      group.className = 'platform-trend-month';
      group.setAttribute('aria-label', new Intl.DateTimeFormat(undefined, { month: 'long', year: 'numeric' }).format(date));
      var stack = document.createElement('span');
      stack.className = 'platform-trend-stack';
      var student = document.createElement('i');
      student.className = 'is-student';
      student.style.height = Math.max(3, (entry[1].student / maximum) * 100) + '%';
      var staff = document.createElement('i');
      staff.className = 'is-staff';
      staff.style.height = Math.max(3, (entry[1].staff / maximum) * 100) + '%';
      stack.append(student, staff);
      var label = document.createElement('small');
      label.textContent = new Intl.DateTimeFormat(undefined, { month: 'short' }).format(date);
      var count = document.createElement('b');
      count.textContent = new Intl.NumberFormat().format(entry[1].student + entry[1].staff);
      group.append(stack, count, label);
      bars.appendChild(group);
    });
    container.replaceChildren(bars);
  }

  function toMonthlyValues(rows) {
    if (!Array.isArray(rows)) return new Array(12).fill(0);
    var values = new Array(12).fill(0);
    rows.forEach(function (row) {
      var month = Number(row.month);
      var total = Number(row.total);
      if (Number.isInteger(month) && month >= 1 && month <= 12 && Number.isFinite(total) && total >= 0) {
        values[month - 1] = total;
      }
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
      fill.setAttribute('d', students ? pathFor(students) + ' L510 154 L30 154 Z' : '');
    }

    document.querySelectorAll('[data-trend-tick]').forEach(function (tick) {
      var percentage = Number(tick.dataset.trendTick);
      tick.textContent = String(highest === 0 ? 0 : Math.round((scale * percentage) / 100));
    });
    document.querySelectorAll('[data-trend-legend]').forEach(function (legend) {
      legend.hidden = trends[legend.dataset.trendLegend] === null;
    });

    var statusNode = document.getElementById('dashboardRegistrationStatus');
    if (statusNode) {
      statusNode.style.display = (students === null && staff === null) ? 'block' : 'none';
    }
  }

  function updateMetrics(metrics) {
    if (!metrics) return;
    ['students', 'staff'].forEach(function (type) {
      var value = metrics[type];
      if (!value) return;
      var total = Number(value.total);
      var active = Number(value.active);
      if (Number.isFinite(total) && total >= 0) {
        document.querySelectorAll('[data-dashboard-metric="' + type + '-total"]').forEach(function (node) {
          node.textContent = new Intl.NumberFormat().format(total);
        });
      }
      if (Number.isFinite(active) && active >= 0) {
        document.querySelectorAll('[data-dashboard-metric="' + type + '-active"]').forEach(function (node) {
          node.textContent = new Intl.NumberFormat().format(active) + ' active';
        });
      }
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
      var cards = Number(school.cards);
      countsById.set(id, { students: students, staff: staff, cards: cards });
      maximum = Math.max(maximum, students, staff);
      maximumStudents = Math.max(maximumStudents, students);
    });

    document.querySelectorAll('[data-school-id]').forEach(function (node) {
      var isFilterMatch = state.filters.schoolId === 'all' || node.dataset.schoolId === String(state.filters.schoolId);
      node.style.opacity = isFilterMatch ? '1' : '0.35';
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

  function updatePlatformStats(stats) {
    if (!stats) return;
    if (typeof stats.schools === 'number') {
      var schoolKpi = document.querySelector('.platform-kpi.kpi-blue .platform-kpi-value');
      if (schoolKpi) schoolKpi.textContent = new Intl.NumberFormat().format(stats.schools);
    }
  }

  function updatePipeline(pipeline) {
    if (!pipeline) return;

    // Update KPI counters
    if (pipeline.stats) {
      ['pending', 'action_required', 'total'].forEach(function (key) {
        var el = document.querySelector('[data-pipeline-metric="' + key + '"]');
        if (el && typeof pipeline.stats[key] === 'number') {
          el.textContent = new Intl.NumberFormat().format(pipeline.stats[key]);
        }
      });
    }

    // Reconcile Queue Items
    var container = document.getElementById('registrationQueueContainer');
    if (!container) return;

    var queue = pipeline.queue;
    if (!Array.isArray(queue) || queue.length === 0) {
      container.innerHTML =
        '<div class="scms-activity-empty" id="registrationQueueEmpty" style="padding:1.5rem;text-align:center;color:var(--text-muted,#64748b)">' +
        '<div style="font-size:1.5rem;margin-bottom:0.35rem">✨</div>' +
        '<strong style="display:block;color:var(--text-title,#0f172a);font-size:0.9rem">No pending registrations</strong>' +
        '<small>All incoming applications have been actioned.</small>' +
        '</div>';
      return;
    }

    var list = document.createElement('div');
    list.className = 'scms-activity-list';
    list.id = 'registrationQueueList';
    list.style.marginTop = '0.75rem';

    queue.forEach(function (item) {
      var qHours = item.hours_in_queue;
      var qWait = qHours < 1 ? 'Just now' : (qHours < 24 ? qHours + 'h waiting' : Math.floor(qHours / 24) + 'd waiting');
      var qStatus = item.status;
      var qStatusColor = qStatus === 'action_required' ? '#d97706' : '#2563eb';
      var qStatusBg = qStatus === 'action_required' ? '#fffbeb' : '#eff6ff';

      var row = document.createElement('a');
      row.href = 'review_staff_registration.php?id=' + item.id;
      row.className = 'scms-activity-row';
      row.style.cssText = 'text-decoration:none;color:inherit;display:flex;align-items:center;gap:0.75rem';

      var icon = document.createElement('span');
      icon.className = 'scms-activity-icon';
      icon.style.background = qStatusBg;
      icon.style.color = qStatusColor;
      icon.innerHTML = '<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" style="width:16px;height:16px"><path d="M9 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-6 9v-1a6 6 0 0 1 6-6h3a6 6 0 0 1 6 6v1H3Z"/></svg>';

      var copy = document.createElement('span');
      copy.className = 'scms-activity-copy';
      var strong = document.createElement('strong');
      strong.textContent = item.first_name + ' ' + item.last_name;
      var textNode = document.createTextNode(' ' + (item.department ? item.department + ' · ' : '') + item.role.replace(/_/g, ' '));
      copy.append(strong, textNode);

      var time = document.createElement('time');
      time.className = 'scms-activity-time';
      time.style.cssText = 'margin-left:auto;white-space:nowrap';
      time.textContent = qWait;

      row.append(icon, copy, time);
      list.appendChild(row);
    });

    container.replaceChildren(list);
  }

  function updateRecentActivities(activities) {
    if (!Array.isArray(activities)) return;
    var list = document.getElementById('recentAccounts');
    if (!list) return;

    if (activities.length === 0) return;

    var fragment = document.createDocumentFragment();
    activities.forEach(function (item) {
      var row = document.createElement('div');
      row.className = 'scms-activity-row';
      row.dataset.search = (item.first_name + ' ' + item.last_name + ' ' + item.role_name).toLocaleLowerCase();

      var icon = document.createElement('span');
      icon.className = 'scms-activity-icon';
      icon.innerHTML = '<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8ZM3 21v-1a6 6 0 0 1 6-6h6a6 6 0 0 1 6 6v1H3Zm16-13v3h-3v2h3v3h2v-3h3v-2h-3V8h-2Z"/></svg>';

      var copy = document.createElement('span');
      copy.className = 'scms-activity-copy';
      var strong = document.createElement('strong');
      strong.textContent = 'New ' + item.role_name.replace(/_/g, ' ') + ' registered';
      var small = document.createElement('small');
      small.textContent = item.first_name + ' ' + item.last_name;
      copy.append(strong, small);

      var time = document.createElement('time');
      time.className = 'scms-activity-time';
      time.textContent = formatDate(item.created_at);

      row.append(icon, copy, time);
      fragment.appendChild(row);
    });

    list.replaceChildren(fragment);
    applySearch();
  }

  async function refreshDashboard() {
    if (state.isSyncing) return;
    state.isSyncing = true;
    updateLiveBadge(state.isLive ? 'live' : 'offline', 'Syncing…');

    try {
      var fetchUrl = new URL(endpoint, window.location.origin + window.location.pathname);
      if (state.filters.academicYear) {
        fetchUrl.searchParams.set('year', state.filters.academicYear);
      }
      if (state.filters.schoolId && state.filters.schoolId !== 'all') {
        fetchUrl.searchParams.set('school_id', state.filters.schoolId);
      }

      var response = await fetch(fetchUrl.toString(), {
        method: 'GET',
        credentials: 'same-origin',
        cache: 'no-store',
        headers: { Accept: 'application/json' }
      });

      if (!response.ok) {
        throw new Error('HTTP ' + response.status);
      }

      var payload = await response.json();
      if (!payload || !payload.metrics || !payload.trends) {
        throw new Error('Invalid dashboard payload');
      }

      // Update state snapshot
      state.metrics = payload.metrics;
      state.trends = payload.trends;
      state.cards = payload.cards;
      state.schools = payload.schools;
      state.platform_stats = payload.platform_stats;
      state.pipeline = payload.pipeline;
      state.recent_activities = payload.recent_activities;
      state.students = payload.students;
      state.staff = payload.staff;
      state.generatedAt = new Date(payload.generated_at || Date.now());

      // Apply dynamic visualization updates
      updateMetrics(payload.metrics);
      updateCardMetrics(payload.cards);
      if (Array.isArray(payload.students)) renderRecords('students', payload.students);
      if (Array.isArray(payload.staff)) renderRecords('staff', payload.staff);
      if (payload.cards && Array.isArray(payload.cards.recent)) renderCards(payload.cards.recent);
      if (payload.cards && Array.isArray(payload.cards.trend)) renderCardTrend(payload.cards.trend);
      drawTrend(payload.trends);
      if (payload.schools) updatePlatformSchools(payload.schools);
      if (payload.platform_stats) updatePlatformStats(payload.platform_stats);
      if (payload.pipeline) updatePipeline(payload.pipeline);
      if (payload.recent_activities) updateRecentActivities(payload.recent_activities);

      hasLoadedInitial = true;
      var updatedAt = new Intl.DateTimeFormat(undefined, { timeStyle: 'short' }).format(state.generatedAt);
      setStatus('recentStudentsStatus', 'Updated ' + updatedAt);
      setStatus('recentStaffStatus', 'Updated ' + updatedAt);
      setStatus('recentCardsStatus', 'Updated ' + updatedAt);
      setStatus('dashboardRegistrationStatus', 'Updated ' + updatedAt);

      updateLiveBadge(state.isLive ? 'live' : 'offline', state.isLive ? 'Live · ' + updatedAt : 'Synced ' + updatedAt);
    } catch (err) {
      console.warn('Dashboard sync issue:', err);
      updateLiveBadge('offline', 'Retrying…');
    } finally {
      state.isSyncing = false;
    }
  }

  function scheduleFetch(delayMs) {
    if (debounceTimer) clearTimeout(debounceTimer);
    debounceTimer = setTimeout(function () {
      refreshDashboard();
    }, delayMs || 300);
  }

  // --- Real-time SSE Connection Management ---

  function connectSSE() {
    if (!window.EventSource || !sseEndpoint) {
      fallbackToPolling();
      return;
    }

    if (eventSource) {
      eventSource.close();
      eventSource = null;
    }

    try {
      var sseUrl = new URL(sseEndpoint, window.location.origin + window.location.pathname);
      if (state.filters.schoolId && state.filters.schoolId !== 'all') {
        sseUrl.searchParams.set('school_id', state.filters.schoolId);
      }
      if (state.filters.academicYear) {
        sseUrl.searchParams.set('year', state.filters.academicYear);
      }

      eventSource = new EventSource(sseUrl.toString(), { withCredentials: true });

      eventSource.addEventListener('connected', function () {
        state.isLive = true;
        reconnectAttempts = 0;
        lastEventTime = Date.now();
        updateLiveBadge('live', 'Live');
      });

      eventSource.addEventListener('dashboard_update', function (e) {
        lastEventTime = Date.now();
        state.isLive = true;
        try {
          var payload = JSON.parse(e.data);
          // Broadcast to other tabs if leading
          if (broadcastChannel && isLeader) {
            broadcastChannel.postMessage({ type: 'invalidation', entities: payload.entities });
          }
        } catch (ex) {
          // ignore parsing error
        }
        scheduleFetch(300);
      });

      eventSource.addEventListener('reconnect', function () {
        // Backend cycled worker; gracefully reconnect
        if (eventSource) eventSource.close();
        setTimeout(connectSSE, 1000);
      });

      eventSource.onerror = function () {
        state.isLive = false;
        updateLiveBadge('offline', 'Reconnecting…');
        if (eventSource) {
          eventSource.close();
          eventSource = null;
        }

        reconnectAttempts++;
        if (reconnectAttempts > 5) {
          fallbackToPolling();
        } else {
          var backoff = Math.min(30000, Math.pow(2, reconnectAttempts) * 1000) + Math.random() * 1000;
          setTimeout(connectSSE, backoff);
        }
      };
    } catch (e) {
      fallbackToPolling();
    }
  }

  function fallbackToPolling() {
    state.isLive = false;
    updateLiveBadge('offline', 'Periodic (25s)');
    if (!pollingTimer) {
      pollingTimer = setInterval(function () {
        if (document.visibilityState === 'visible') {
          refreshDashboard();
        }
      }, 25000);
    }
  }

  function attemptLeadership() {
    isLeader = true;
    if (broadcastChannel) {
      broadcastChannel.postMessage({ type: 'leader_ping', tabId: currentTabId });
    }
    connectSSE();
  }

  function resignLeadership() {
    isLeader = false;
    if (eventSource) {
      eventSource.close();
      eventSource = null;
    }
    updateLiveBadge('live', 'Follower');
  }

  function updateHistoryUrl() {
    try {
      var url = new URL(window.location);
      if (state.filters.academicYear) {
        url.searchParams.set('year', state.filters.academicYear);
      } else {
        url.searchParams.delete('year');
      }
      if (state.filters.schoolId && state.filters.schoolId !== 'all') {
        url.searchParams.set('school_id', state.filters.schoolId);
      } else {
        url.searchParams.delete('school_id');
      }
      window.history.replaceState({}, '', url.toString());
    } catch (e) {}
  }

  function initFilterControls() {
    var yearSelect = document.getElementById('academicYearSelect') || document.getElementById('tenantAcademicYearSelect');
    var globalSchoolSelect = document.getElementById('globalSchoolFilter');
    var panelSchoolFilter = document.getElementById('schoolFilter');

    var urlParams = new URLSearchParams(window.location.search);
    var urlYear = urlParams.get('year');
    var savedYear = urlYear || (typeof localStorage !== 'undefined' ? localStorage.getItem('scms_academic_year') : null);
    var urlSchool = urlParams.get('school_id') || 'all';

    if (yearSelect) {
      if (savedYear && Array.from(yearSelect.options).some(function (opt) { return opt.value === savedYear; })) {
        yearSelect.value = savedYear;
      }
      state.filters.academicYear = yearSelect.value;

      yearSelect.addEventListener('change', function () {
        state.filters.academicYear = this.value;
        try { localStorage.setItem('scms_academic_year', this.value); } catch (e) {}
        updateHistoryUrl();
        if (eventSource) {
          connectSSE();
        }
        scheduleFetch(50);
      });
    }

    function onSchoolChange(val) {
      state.filters.schoolId = val;
      if (globalSchoolSelect && globalSchoolSelect.value !== val) {
        globalSchoolSelect.value = val;
      }
      if (panelSchoolFilter && panelSchoolFilter.value !== val) {
        panelSchoolFilter.value = val;
      }
      updateHistoryUrl();
      if (eventSource) {
        connectSSE();
      }
      scheduleFetch(50);
    }

    if (globalSchoolSelect) {
      if (urlSchool && Array.from(globalSchoolSelect.options).some(function (opt) { return opt.value === urlSchool; })) {
        globalSchoolSelect.value = urlSchool;
      }
      state.filters.schoolId = globalSchoolSelect.value;
      globalSchoolSelect.addEventListener('change', function () {
        onSchoolChange(this.value);
      });
    }

    if (panelSchoolFilter) {
      panelSchoolFilter.addEventListener('change', function () {
        onSchoolChange(this.value);
      });
    }
  }

  // Multi-tab coordination lifecycle
  if (broadcastChannel) {
    attemptLeadership();
    window.addEventListener('beforeunload', function () {
      if (isLeader) {
        broadcastChannel.postMessage({ type: 'leader_resign', tabId: currentTabId });
      }
    });
  } else {
    connectSSE();
  }

  // Initial Filter Controls Binding & Snapshot Fetch
  initFilterControls();
  refreshDashboard();

  // Search input binding
  if (searchInput) searchInput.addEventListener('input', applySearch);

  // Tab visibility changes
  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'visible') {
      var isStale = !state.generatedAt || (Date.now() - state.generatedAt.getTime() > 15000);
      if (isStale) {
        scheduleFetch(100);
      }
      if (!eventSource && !pollingTimer) {
        connectSSE();
      }
    }
  });

  window.addEventListener('focus', function () {
    scheduleFetch(200);
  });
})();

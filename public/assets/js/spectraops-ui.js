/* ==========================================================================
   SpectraOps UI helpers  v1.0   (no dependencies, ES2017)
   - SO.esc / SO.fmt / SO.relTime / SO.metricClass / SO.statusPill / SO.sparkline
   - SO.open / SO.close   (dialogs + drawers, focus trap, Esc, restore focus)
   - SO.toast
   - SO.openDeployment    (fills the diagnostics drawer)
   - delegated hooks: [data-open] [data-close] [data-nav-toggle] [data-copy]
                      [data-confirm] [data-toggle-password] [data-dep-open]
   Thresholds below MUST mirror public/api/v1/telemetry/ingest.php.
   ========================================================================== */
(function () {
  'use strict';
  var SO = (window.SO = window.SO || {});

  /* ---- thresholds (same numbers ingest.php uses to set status) ---------- */
  SO.thresholds = {
    latency: { warn: 500, crit: 1500 },        // ms   (> warn, > crit)
    disk: { warn: 3, crit: 1 },                // GB free (< warn, < crit); 0 = unknown
    heartbeat: { stale: 30 * 60, dead: 2 * 3600 } // seconds (fleet_monitor.php)
  };

  /* ---- text + formatting ------------------------------------------------ */
  var ESC = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
  SO.esc = function (s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return ESC[c]; });
  };
  var isNum = function (v) { return v !== null && v !== undefined && v !== '' && !isNaN(Number(v)); };
  SO.fmt = {
    int: function (v) { return isNum(v) ? Math.round(Number(v)).toLocaleString() : '—'; },
    ms: function (v) {
      if (!isNum(v)) return '—';
      v = Number(v);
      return v < 0 ? 'DB down' : Math.round(v).toLocaleString() + ' ms';
    },
    mb: function (v) { return isNum(v) && Number(v) > 0 ? Math.round(Number(v)).toLocaleString() + ' MB' : '—'; },
    gb: function (v) { return isNum(v) && Number(v) > 0 ? (Math.round(Number(v) * 10) / 10).toLocaleString() + ' GB' : '—'; }
  };

  /* Returns '' | 'is-hot' | 'is-crit' */
  SO.metricClass = function (kind, v) {
    if (!isNum(v)) return '';
    v = Number(v);
    var t = SO.thresholds;
    if (kind === 'latency') return v < 0 || v > t.latency.crit ? 'is-crit' : v > t.latency.warn ? 'is-hot' : '';
    if (kind === 'disk') return v <= 0 ? '' : v < t.disk.crit ? 'is-crit' : v < t.disk.warn ? 'is-hot' : '';
    return '';
  };

  /* "2026-11-16 13:52:00" (server local) or ISO -> Date. Safari needs the T. */
  SO.parseDate = function (s) {
    if (!s) return null;
    var d = new Date(/^\d{4}-\d{2}-\d{2} \d/.test(s) ? s.replace(' ', 'T') : s);
    return isNaN(d.getTime()) ? null : d;
  };
  /* -> { text, level: 'never' | 'fresh' | 'stale' | 'dead' } */
  SO.relTime = function (s) {
    var d = SO.parseDate(s);
    if (!d) return { text: 'Never', level: 'never' };
    return SO.relFromSec(Math.floor((Date.now() - d.getTime()) / 1000));
  };
  SO.relFromSec = function (sec) {
    var text;
    sec = Math.max(0, Number(sec) || 0);
    if (sec < 60) text = sec + 's ago';
    else if (sec < 3600) text = Math.floor(sec / 60) + 'm ago';
    else if (sec < 86400) text = Math.floor(sec / 3600) + 'h ' + Math.floor((sec % 3600) / 60) + 'm ago';
    else text = Math.floor(sec / 86400) + 'd ago';
    var h = SO.thresholds.heartbeat;
    return { text: text, level: sec >= h.dead ? 'dead' : sec >= h.stale ? 'stale' : 'fresh' };
  };
  SO.relClass = function (level) { return level === 'dead' ? 'is-dead' : level === 'stale' ? 'is-stale' : level === 'never' ? 'is-muted' : ''; };

  /* ---- status ----------------------------------------------------------- */
  var PILL = { healthy: 'pill-ok', warning: 'pill-warn', critical: 'pill-crit', unreachable: 'pill-dead' };
  var ROW = { critical: 'row-crit', warning: 'row-warn', unreachable: 'row-dead' };
  SO.statusPill = function (status, reason) {
    var s = String(status || 'unknown').toLowerCase();
    return '<span class="pill ' + (PILL[s] || 'pill-dead') + '"' + (reason ? ' title="' + SO.esc(reason) + '"' : '') + '>' + SO.esc(s) + '</span>';
  };
  SO.rowClass = function (status) { return ROW[String(status || '').toLowerCase()] || ''; };

  /* ---- theme toggle ---------------------------------------------------- */
  SO.setTheme = function (theme) {
    if (theme === 'dark') {
      document.documentElement.setAttribute('data-theme', 'dark');
      try { localStorage.setItem('so_theme', 'dark'); } catch (_) {}
    } else {
      document.documentElement.removeAttribute('data-theme');
      try { localStorage.setItem('so_theme', 'light'); } catch (_) {}
    }
    var btn = document.querySelector('[data-theme-toggle]');
    if (btn) {
      btn.setAttribute('aria-pressed', theme === 'dark' ? 'true' : 'false');
      btn.title = theme === 'dark' ? 'Switch to Light Mode' : 'Switch to Dark Mode';
    }
  };

  SO.toggleTheme = function () {
    var isDark = document.documentElement.getAttribute('data-theme') === 'dark';
    SO.setTheme(isDark ? 'light' : 'dark');
  };

  /* Initialize theme from localStorage or system preference immediately */
  try {
    var savedTheme = localStorage.getItem('so_theme');
    if (savedTheme === 'dark' || (!savedTheme && window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches)) {
      document.documentElement.setAttribute('data-theme', 'dark');
    }
  } catch (_) {}

  /* ---- tiny sparkline (values -> inline SVG path) ----------------------- */
  SO.sparkline = function (values, label) {
    var v = (values || []).map(Number).filter(function (n) { return !isNaN(n) && n >= 0; });
    if (v.length < 2) return '';
    var W = 240, H = 44, pad = 3, min = Math.min.apply(null, v), max = Math.max.apply(null, v), span = max - min || 1;
    var pts = v.map(function (n, i) {
      return (i / (v.length - 1) * W).toFixed(1) + ' ' + (H - pad - (n - min) / span * (H - pad * 2)).toFixed(1);
    });
    return '<svg class="spark" viewBox="0 0 ' + W + ' ' + H + '" preserveAspectRatio="none" role="img" aria-label="' + SO.esc(label || 'Trend') + '"><path d="M' + pts.join(' L') + '"/></svg>';
  };

  SO.getCsrfToken = function () {
    var m = document.querySelector('meta[name="csrf-token"]');
    return (m && m.content) ? m.content : (window.SPECTRAOPS_CSRF || '');
  };
  SO.fetchWithCsrf = function (url, opts) {
    opts = opts || {};
    var headers = Object.assign({}, opts.headers || {}, { 'X-CSRF-Token': SO.getCsrfToken() });
    return fetch(url, Object.assign({}, opts, { headers: headers, credentials: 'same-origin' })).then(function (r) {
      if (r.status === 403 || r.status === 419) {
        return fetch('api/ai/csrf-token', { credentials: 'same-origin' })
          .then(function (cr) { return cr.ok ? cr.json() : null; })
          .then(function (cj) {
            var tok = cj && cj.data && cj.data.csrf_token ? cj.data.csrf_token : '';
            if (tok) {
              var m = document.querySelector('meta[name="csrf-token"]');
              if (m) m.content = tok;
              headers['X-CSRF-Token'] = tok;
              return fetch(url, Object.assign({}, opts, { headers: headers, credentials: 'same-origin' }));
            }
            return r;
          });
      }
      return r;
    });
  };

  /* ---- toast ------------------------------------------------------------ */
  var toastTimer;
  SO.toast = function (msg) {
    var el = document.getElementById('toast');
    if (!el) {
      el = document.createElement('div');
      el.id = 'toast'; el.className = 'toast';
      el.setAttribute('role', 'status'); el.setAttribute('aria-live', 'polite');
      document.body.appendChild(el);
    }
    el.textContent = msg;
    el.classList.add('is-visible');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { el.classList.remove('is-visible'); }, 3200);
  };

  /* ---- overlays (dialog / drawer) -------------------------------------- */
  var lastFocus = null;
  var FOCUSABLE = 'a[href], button:not([disabled]), input:not([type=hidden]):not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';
  var $ = function (sel) { return typeof sel === 'string' ? document.querySelector(sel) : sel; };

  SO.open = function (sel) {
    var el = $(sel);
    if (!el) return;
    lastFocus = document.activeElement;
    el.classList.add('is-open');
    el.setAttribute('aria-hidden', 'false');
    document.body.classList.add('has-overlay');
    var panel = el.querySelector('.dialog, .drawer');
    var first = el.querySelector('[autofocus]') || (panel && panel.querySelector('input:not([type=hidden]), select, textarea')) || (panel && panel.querySelector(FOCUSABLE)) || panel;
    if (first) first.focus();
  };
  SO.close = function (sel) {
    var el = sel ? $(sel) : document.querySelector('.overlay.is-open');
    if (!el) return;
    el.classList.remove('is-open');
    el.setAttribute('aria-hidden', 'true');
    if (!document.querySelector('.overlay.is-open')) document.body.classList.remove('has-overlay');
    if (lastFocus && document.contains(lastFocus)) lastFocus.focus();
    lastFocus = null;
  };

  /* ---- deployment diagnostics drawer ----------------------------------- *
     Expects the drawer markup from reference/deployments.html (ids dep-*).   */
  SO.openDeployment = function (dep, opts) {
    opts = opts || {};
    var set = function (id, v) { var e = document.getElementById(id); if (e) e.textContent = v; };
    var html = function (id, v) { var e = document.getElementById(id); if (e) e.innerHTML = v; };
    var status = dep.computed_status || dep.status || 'healthy';
    set('dep-title', dep.client_name || 'Deployment');
    set('dep-domain', dep.deployment_domain || '');
    html('dep-status', SO.statusPill(status));
    set('dep-reason', dep.status_reason || 'Normal operation');
    set('dep-product', (dep.product_name || '—') + (dep.current_version ? '  v' + dep.current_version : ''));
    set('dep-env', (dep.environment || 'production'));
    set('dep-ip', dep.server_ip || 'Awaiting heartbeat');
    set('dep-stack', (dep.php_version ? 'PHP ' + dep.php_version : 'PHP ?') + '  /  ' + (dep.mysql_version ? 'DB ' + dep.mysql_version : 'DB ?'));
    set('dep-os', dep.os_info || 'Unknown');
    set('dep-key', dep.token_preview || '—');
    /* heartbeat_ago (seconds) is optional; it lets static demos and APIs skip timestamp parsing */
    var hb = dep.heartbeat_ago != null ? SO.relFromSec(dep.heartbeat_ago) : SO.relTime(dep.last_heartbeat_at || dep.heartbeat_recorded_at);
    set('dep-heartbeat', hb.text);
    var tile = function (id, text, cls) { var e = document.getElementById(id); if (e) { e.textContent = text; e.className = cls || ''; } };
    tile('dep-latency', SO.fmt.ms(dep.db_latency_ms), SO.metricClass('latency', dep.db_latency_ms));
    tile('dep-memory', SO.fmt.mb(dep.memory_usage_mb));
    tile('dep-disk', SO.fmt.gb(dep.storage_free_gb), SO.metricClass('disk', dep.storage_free_gb));
    tile('dep-users', SO.fmt.int(dep.active_users_24h));
    var spark = SO.sparkline(dep.series, 'Database latency, recent heartbeats');
    html('dep-spark', spark);
    var sw = document.getElementById('dep-spark-wrap');
    if (sw) sw.hidden = !spark;
    var visit = document.getElementById('dep-visit');
    if (visit) {
      var ok = /^[a-z0-9]([a-z0-9.-]*[a-z0-9])?(:\d{1,5})?$/i.test(dep.deployment_domain || '');
      if (ok) { visit.href = 'https://' + dep.deployment_domain; visit.hidden = false; } else { visit.hidden = true; }
    }
    var rm = document.getElementById('dep-remove');
    if (rm) { if (opts.removeHref) { rm.href = opts.removeHref; rm.hidden = false; } else { rm.hidden = true; } }
    SO.open('#dep-drawer');
  };

  /* ---- error incident dialog ------------------------------------------- *
     Expects the dialog markup from reference/errors.html (ids err-*).        */
  SO.errorPill = function (level) {
    var l = String(level || '').toUpperCase();
    var cls = /WARN/.test(l) ? 'pill-warn' : /CRIT|FATAL|EXCEPTION|ERROR/.test(l) ? 'pill-crit' : 'pill-dead';
    return '<span class="pill ' + cls + '">' + SO.esc(l || 'UNKNOWN') + '</span>';
  };
  SO.openError = function (err, opts) {
    opts = opts || {};
    var set = function (id, v) { var e = document.getElementById(id); if (e) e.textContent = v; };
    var lvl = document.getElementById('err-level');
    if (lvl) lvl.innerHTML = SO.errorPill(err.error_level);
    set('err-message', err.error_message || '');
    set('err-client', (err.client_name || '—') + (err.deployment_domain ? '  (' + err.deployment_domain + ')' : ''));
    set('err-location', err.file_path ? err.file_path + ':' + (err.line_number || 0) : (err.request_uri || 'Unknown'));
    set('err-count', SO.fmt.int(err.occurrences) + (Number(err.occurrences) === 1 ? ' event' : ' events'));
    set('err-first', err.first_seen_at || '—');
    set('err-last', err.last_seen_at || '—');
    set('err-trace', err.stack_trace || 'No stack trace was sent for this incident.');
    var clr = document.getElementById('err-clear');
    if (clr) { if (opts.clearHref) { clr.href = opts.clearHref; clr.hidden = false; } else { clr.hidden = true; } }
    var draftInp = document.getElementById('err-draft-id');
    var draftBtn = document.getElementById('err-draft-btn');
    if (draftInp) { draftInp.value = err.id ? String(err.id) : ''; }
    if (draftBtn) { draftBtn.hidden = !err.id; }
    SO.open('#err-dialog');
  };

  /* ---- delegated behaviour --------------------------------------------- */
  document.addEventListener('click', function (e) {
    var t = e.target;
    if (t && t.nodeType !== 1) t = t.parentElement;
    if (!t || !t.closest) return;
    var themeEl = t.closest('[data-theme-toggle]');
    if (themeEl) {
      e.preventDefault();
      SO.toggleTheme();
      return;
    }
    var errEl = t.closest('[data-err-open]');
    if (errEl) {
      e.preventDefault();
      try { SO.openError(JSON.parse(errEl.getAttribute('data-err')), { clearHref: errEl.getAttribute('data-clear-href') || '' }); }
      catch (err) { console.error('SpectraOps: bad data-err JSON', err); }
      return;
    }
    var openEl = t.closest('[data-open]');
    if (openEl) {
      e.preventDefault();
      var targetSel = openEl.getAttribute('data-open');
      if (targetSel === '#dlg-ai-kb') {
        var kbId = document.getElementById('ai-kb-id');
        var kbTitle = document.getElementById('ai-kb-title');
        var kbContent = document.getElementById('ai-kb-content');
        var kbModalTitle = document.getElementById('ai-kb-modal-title');
        if (kbId) kbId.value = '0';
        if (kbTitle) kbTitle.value = '';
        if (kbContent) kbContent.value = '';
        if (kbModalTitle) kbModalTitle.textContent = 'Add Knowledge Entry';
      }
      SO.open(targetSel);
      return;
    }
    var rtlBtn = t.closest('[data-rtl-toggle]');
    if (rtlBtn) {
      e.preventDefault();
      var rtlTarget = document.querySelector(rtlBtn.getAttribute('data-rtl-toggle'));
      if (rtlTarget) {
        var nextDir = rtlTarget.getAttribute('dir') === 'rtl' ? 'ltr' : 'rtl';
        rtlTarget.setAttribute('dir', nextDir);
        rtlBtn.setAttribute('aria-pressed', nextDir === 'rtl' ? 'true' : 'false');
      }
      return;
    }
    var agEdit = t.closest('[data-ai-agent-edit]');
    if (agEdit) {
      e.preventDefault();
      try {
        var ag = JSON.parse(agEdit.getAttribute('data-ai-agent-edit') || '{}');
        var setVal = function (id, v) { var el = document.getElementById(id); if (el) el.value = v; };
        setVal('ai-agent-id', ag.id || '');
        setVal('ai-agent-model', ag.model || 'openai/gpt-oss-120b');
        var modelSel = document.getElementById('ai-agent-model');
        if (modelSel && !modelSel.value) modelSel.value = 'openai/gpt-oss-120b';
        setVal('ai-agent-limit', ag.daily_token_limit || 50000);
        setVal('ai-agent-prompt', ag.system_prompt || '');
        var chk = document.getElementById('ai-agent-approval');
        if (chk) chk.checked = !!Number(ag.requires_approval);
        var hdr = document.getElementById('ai-agent-title');
        if (hdr) hdr.textContent = 'Edit Agent: ' + (ag.name || '');
        SO.open('#dlg-ai-agent');
      } catch (err) { console.error('SpectraOps: bad data-ai-agent-edit JSON', err); }
      return;
    }
    var kbEdit = t.closest('[data-ai-kb-edit]');
    if (kbEdit) {
      e.preventDefault();
      try {
        var kb = JSON.parse(kbEdit.getAttribute('data-ai-kb-edit') || '{}');
        var setKb = function (id, v) { var el = document.getElementById(id); if (el) el.value = v; };
        setKb('ai-kb-id', kb.id || '0');
        setKb('ai-kb-category', kb.category || 'company');
        setKb('ai-kb-lang', kb.lang || 'en');
        setKb('ai-kb-title', kb.title || '');
        setKb('ai-kb-content', kb.content || '');
        var kbHdr = document.getElementById('ai-kb-modal-title');
        if (kbHdr) kbHdr.textContent = 'Edit Knowledge Entry';
        SO.open('#dlg-ai-kb');
      } catch (err) { console.error('SpectraOps: bad data-ai-kb-edit JSON', err); }
      return;
    }
    var rcptBtn = t.closest('[data-ai-receipt-open]');
    if (rcptBtn) {
      e.preventDefault();
      var setR = function (id, v) { var el = document.getElementById(id); if (el) el.value = v; };
      setR('ai-rcpt-invoice', rcptBtn.getAttribute('data-ai-receipt-open') || '');
      setR('ai-rcpt-amount', rcptBtn.getAttribute('data-ai-receipt-amount') || '');
      setR('ai-rcpt-currency', rcptBtn.getAttribute('data-ai-receipt-currency') || 'SDG');
      SO.open('#dlg-ai-receipt');
      return;
    }
    var presetBtn = t.closest('[data-cmd-preset]');
    if (presetBtn) {
      e.preventDefault();
      var cmdInp = document.getElementById('cmd-input');
      if (cmdInp) {
        cmdInp.value = presetBtn.getAttribute('data-cmd-preset') || '';
        cmdInp.focus();
      }
      return;
    }
    var dismissBtn = t.closest('[data-cmd-dismiss]');
    if (dismissBtn) {
      e.preventDefault();
      var el = document.querySelector(dismissBtn.getAttribute('data-cmd-dismiss'));
      if (el) el.remove();
      return;
    }
    var cloudVoiceBtn = t.closest('[data-cmd-cloud-voice]');
    if (cloudVoiceBtn) {
      e.preventDefault();
      var cvOn = cloudVoiceBtn.getAttribute('aria-pressed') !== 'true';
      cloudVoiceBtn.setAttribute('aria-pressed', cvOn ? 'true' : 'false');
      cloudVoiceBtn.textContent = cvOn ? 'Cloud Voice: On' : 'Cloud Voice: Off';
      try { localStorage.setItem('so_cmd_cloud_voice', cvOn ? '1' : '0'); } catch (_) {}
      return;
    }
    var ttsBtn = t.closest('[data-cmd-tts]');
    if (ttsBtn) {
      e.preventDefault();
      var on = ttsBtn.getAttribute('aria-pressed') !== 'true';
      ttsBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
      Array.prototype.forEach.call(document.querySelectorAll('[data-cmd-tts-label]'), function (l) { l.textContent = on ? 'On' : 'Off'; });
      ttsBtn.textContent = on ? 'Speak Reply: On' : 'Speak Reply: Off';
      try { localStorage.setItem('so_cmd_tts', on ? '1' : '0'); } catch (_) {}
      if (on) {
        var replies = document.querySelectorAll('[data-spoken-reply]');
        var lastReply = replies.length ? replies[replies.length - 1].getAttribute('data-spoken-reply') : '';
        if (lastReply && SO.speakBritish) SO.speakBritish(lastReply);
      }
      return;
    }
    var testVoiceBtn = t.closest('[data-cmd-voice-test]');
    if (testVoiceBtn) {
      e.preventDefault();
      if (SO.speakBritish) SO.speakBritish('Good day. Friday online. SpectraOps systems and cloud worker are ready.');
      return;
    }
    var attachBtn = t.closest('[data-cmd-attach]');
    if (attachBtn) {
      e.preventDefault();
      var fi = document.getElementById('cmd-file-input');
      if (fi) fi.click();
      return;
    }
    var clearFileBtn = t.closest('[data-cmd-file-clear]');
    if (clearFileBtn) {
      e.preventDefault();
      var fi2 = document.getElementById('cmd-file-input');
      var chip = document.getElementById('cmd-file-chip');
      if (fi2) fi2.value = '';
      if (chip) chip.hidden = true;
      return;
    }
    var micBtn = t.closest('[data-cmd-mic]');
    if (micBtn) {
      e.preventDefault();
      var useCloudVoice = false;
      try { useCloudVoice = localStorage.getItem('so_cmd_cloud_voice') === '1'; } catch (_) {}
      if (useCloudVoice && navigator.mediaDevices && window.MediaRecorder) {
        if (SO._mediaRec && SO._mediaRec.state === 'recording') {
          SO._mediaRec.stop();
          micBtn.classList.remove('btn-danger');
          return;
        }
        navigator.mediaDevices.getUserMedia({ audio: true }).then(function (stream) {
          var chunks = [];
          var rec = new MediaRecorder(stream);
          SO._mediaRec = rec;
          micBtn.classList.add('btn-danger');
          SO.toast('Recording… tap mic again to transcribe via Groq Whisper');
          rec.ondataavailable = function (ev) { if (ev.data && ev.data.size > 0) chunks.push(ev.data); };
          rec.onstop = function () {
            stream.getTracks().forEach(function (tr) { tr.stop(); });
            var blob = new Blob(chunks, { type: rec.mimeType || 'audio/webm' });
            var fd = new FormData();
            fd.append('audio', blob, 'voice.webm');
            var stEl = document.getElementById('cmd-stream');
            var sid = stEl ? (stEl.getAttribute('data-session-id') || '') : '';
            if (sid) fd.append('session_id', sid);
            SO.fetchWithCsrf('api/ai/commander/transcribe', {
              method: 'POST',
              body: fd
            }).then(function (r) { return r.json(); }).then(function (res) {
              var inp = document.getElementById('cmd-input');
              if (res && res.status === 'success' && res.data && res.data.text && inp) {
                inp.value = res.data.text;
                inp.focus();
              } else {
                SO.toast((res && res.message) ? res.message : 'Whisper transcription failed');
              }
            }).catch(function () { SO.toast('Cloud voice upload failed'); });
          };
          rec.start();
        }).catch(function () { SO.toast('Microphone permission denied'); });
        return;
      }
      var SR = window.SpeechRecognition || window.webkitSpeechRecognition;
      if (!SR) { SO.toast('Voice input not supported in this browser'); return; }
      var rec = new SR();
      rec.lang = 'en-US';
      rec.onresult = function (ev) {
        var inp = document.getElementById('cmd-input');
        if (inp && ev.results && ev.results[0]) inp.value = ev.results[0][0].transcript;
      };
      rec.start();
      return;
    }
    var depEl = t.closest('[data-dep-open]');
    if (depEl) {
      e.preventDefault();
      try { SO.openDeployment(JSON.parse(depEl.getAttribute('data-dep')), { removeHref: depEl.getAttribute('data-remove-href') || '' }); }
      catch (err) { console.error('SpectraOps: bad data-dep JSON', err); }
      return;
    }
    if (t.closest('[data-close]')) { e.preventDefault(); SO.close(t.closest('.overlay')); return; }
    if (t.classList && t.classList.contains('overlay')) { SO.close(t); return; }
    var grpBtn = t.closest('[data-sidebar-group-toggle]');
    if (grpBtn) {
      e.preventDefault();
      var grpId = grpBtn.getAttribute('data-sidebar-group-toggle');
      var grpEl = grpId ? document.getElementById(grpId) : null;
      if (grpEl) {
        var collapsed = grpEl.classList.toggle('is-collapsed');
        grpBtn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
        try {
          var saved = JSON.parse(localStorage.getItem('so_rail_groups') || '{}');
          saved[grpId] = collapsed ? 1 : 0;
          localStorage.setItem('so_rail_groups', JSON.stringify(saved));
        } catch (_) {}
      }
      return;
    }
    var nav = t.closest('[data-nav-toggle]');
    if (nav) {
      var isMobile = window.matchMedia && window.matchMedia('(max-width: 720px)').matches;
      if (isMobile) {
        var openNow = document.body.classList.toggle('rail-open');
        nav.setAttribute('aria-expanded', openNow ? 'true' : 'false');
      } else {
        var hiddenNow = document.body.classList.toggle('rail-hidden');
        nav.setAttribute('aria-expanded', hiddenNow ? 'false' : 'true');
        try { localStorage.setItem('so_rail_hidden', hiddenNow ? '1' : '0'); } catch (_) {}
      }
      return;
    }
    if (document.body.classList.contains('rail-open') && !t.closest('.rail')) {
      document.body.classList.remove('rail-open');
      var navBtn = document.querySelector('[data-nav-toggle]');
      if (navBtn) navBtn.setAttribute('aria-expanded', 'false');
    }
    var cp = t.closest('[data-copy]');
    if (cp) {
      var src = document.querySelector(cp.getAttribute('data-copy'));
      if (src) {
        var val = 'value' in src ? src.value : src.textContent;
        (navigator.clipboard ? navigator.clipboard.writeText(val) : Promise.reject()).then(
          function () { SO.toast('Copied to clipboard'); },
          function () { if (src.select) { src.select(); document.execCommand('copy'); SO.toast('Copied to clipboard'); } }
        );
      }
      return;
    }
    var pw = t.closest('[data-toggle-password]');
    if (pw) {
      var inp = document.querySelector(pw.getAttribute('data-toggle-password'));
      if (inp) {
        var show = inp.type === 'password';
        inp.type = show ? 'text' : 'password';
        pw.setAttribute('aria-pressed', show ? 'true' : 'false');
        pw.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
      }
    }
    var cf = t.closest('[data-confirm]');
    if (cf && !window.confirm(cf.getAttribute('data-confirm'))) { e.preventDefault(); }
  });

  document.addEventListener('keydown', function (e) {
    var open = document.querySelector('.overlay.is-open');
    if (!open) { if (e.key === 'Escape') document.body.classList.remove('rail-open'); return; }
    if (e.key === 'Escape') { SO.close(open); return; }
    if (e.key === 'Tab') {
      var f = Array.prototype.filter.call(open.querySelectorAll(FOCUSABLE), function (n) { return n.offsetParent !== null; });
      if (!f.length) return;
      var first = f[0], last = f[f.length - 1];
      if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
      else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    }
  });

  /* POST forms: show a busy state on the submit button (no double submits). */
  document.addEventListener('submit', function (e) {
    var f = e.target;
    if (!f || (f.method || '').toLowerCase() !== 'post') return;
    if (f.hasAttribute('data-ajax-conn-form')) {
      e.preventDefault();
      var kind = f.getAttribute('data-ajax-conn-form');
      var ep = f.getAttribute('data-conn-endpoint') || '';
      var subBtn = f.querySelector('button[type=submit], button:not([type])');
      if (subBtn) subBtn.setAttribute('aria-busy', 'true');
      var fd = new FormData(f);
      var payload = {};
      fd.forEach(function (v, k) { payload[k] = v; });
      SO.fetchWithCsrf(ep, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
      }).then(function (r) { return r.json().then(function (j) { return { ok: r.ok, json: j }; }); })
        .then(function (res) {
          if (subBtn) subBtn.removeAttribute('aria-busy');
          if (!res.ok || !res.json || res.json.status !== 'success') {
            SO.toast((res.json && res.json.message) ? res.json.message : 'Save failed');
            return;
          }
          var d = res.json.data || {};
          if (kind === 'email_save') {
            f.querySelectorAll('input[type=password]').forEach(function (inp) {
              if (inp.value) { inp.value = ''; inp.placeholder = '•••••••• (configured)'; }
            });
            var em = d.readiness && d.readiness.channels ? d.readiness.channels.email_info_algaletech : null;
            if (em) {
              var setPill = function (id, ok, lbl) {
                var el = document.getElementById(id);
                if (!el) return;
                el.className = 'pill ' + (ok ? 'pill-ok' : 'pill-warn');
                el.textContent = lbl + ': ' + (ok ? 'Configured' : 'Missing');
              };
              setPill('conn-pill-imap', em.imap === 'configured', 'IMAP');
              setPill('conn-pill-smtp', em.smtp === 'configured', 'SMTP');
              setPill('conn-pill-cpanel', em.cpanel === 'configured', 'cPanel');
              var stEl = document.getElementById('conn-strip-email');
              if (stEl) {
                var ready = em.imap === 'configured' && em.smtp === 'configured';
                stEl.className = 'strip-value ' + (ready ? 'is-ok' : 'is-warn');
                stEl.textContent = ready ? 'Ready' : 'Pending';
              }
            }
            SO.toast('Email settings saved (' + ((d.updated_keys || []).length) + ' key(s) updated)');
          } else if (kind === 'email_test') {
            var r = d.results || {};
            SO.toast('Email test — IMAP: ' + (r.imap || '?') + ' | SMTP: ' + (r.smtp || '?') + ' | cPanel: ' + (r.cpanel || '?'));
          } else if (kind === 'bridges_save') {
            f.querySelectorAll('input[type=password]').forEach(function (inp) {
              if (inp.value) { inp.value = ''; inp.placeholder = '•••••••• (set)'; }
            });
            SO.toast('AI & Bridge keys updated (' + ((d.updated_keys || []).length) + ' key(s))');
          } else if (kind === 'bridge_toggle') {
            var on = !!Number(d.is_enabled);
            if (subBtn) {
              subBtn.className = 'btn btn-sm ' + (on ? 'btn-ghost' : 'btn-primary');
              subBtn.textContent = on ? 'Disable' : 'Enable';
            }
            SO.toast((d.provider || 'Connector') + (on ? ' enabled' : ' disabled'));
          } else if (kind === 'social_connect') {
            f.querySelectorAll('input[type=password]').forEach(function (inp) { inp.value = ''; });
            SO.toast('Connected ' + (d.platform || 'social') + ' channel (#' + (d.account_id || '') + ')');
          } else if (kind === 'social_disconnect') {
            var row = f.closest('tr');
            if (row) row.remove();
            SO.toast('Social channel disconnected');
          } else if (kind === 'social_sync') {
            SO.toast('Synced ' + (d.posts_synced || 0) + ' post(s), ' + (d.leads_captured || 0) + ' lead(s)');
          }
        }).catch(function () {
          if (subBtn) subBtn.removeAttribute('aria-busy');
          SO.toast('Request failed');
        });
      return;
    }
    if (f.id === 'cmd-form') {
      var ci = document.getElementById('cmd-input');
      var cf = document.getElementById('cmd-file-input');
      var hasMsg = ci && ci.value.trim().length > 0;
      var hasFile = cf && cf.files && cf.files.length > 0;
      if (!hasMsg && !hasFile) {
        e.preventDefault();
        if (ci) ci.focus();
        return;
      }
      try {
        if (localStorage.getItem('so_cmd_tts') === '1') {
          sessionStorage.setItem('so_cmd_pending_tts', '1');
        }
      } catch (_) {}
    }
    if (f.hasAttribute('data-no-busy')) return;
    var b = f.querySelector('button[type=submit], button:not([type])');
    if (b) b.setAttribute('aria-busy', 'true');
  });

  /* ---- Friday British English (en-GB) Speech Engine --------------------- */
  var GB_PRIORITY = ['Google UK English Female', 'Microsoft Libby', 'Microsoft Sonia', 'Serena', 'Daniel', 'Kate'];
  SO.pickBritishVoice = function () {
    if (!window.speechSynthesis) return null;
    var voices = window.speechSynthesis.getVoices() || [];
    var savedName = '';
    try { savedName = localStorage.getItem('so_cmd_voice') || ''; } catch (_) {}
    if (savedName) {
      var exact = voices.find(function (v) { return v.name === savedName; });
      if (exact) return exact;
    }
    var gb = voices.filter(function (v) { return /^en[-_]GB/i.test(v.lang || ''); });
    for (var i = 0; i < GB_PRIORITY.length; i++) {
      var hit = gb.find(function (v) { return v.name.indexOf(GB_PRIORITY[i]) !== -1; });
      if (hit) return hit;
    }
    return gb[0] || voices.find(function (v) { return /^en/i.test(v.lang || ''); }) || null;
  };
  SO.populateBritishVoices = function () {
    var sel = document.getElementById('cmd-voice-select');
    if (!sel || !window.speechSynthesis) return;
    var voices = window.speechSynthesis.getVoices() || [];
    var gb = voices.filter(function (v) { return /^en[-_]GB/i.test(v.lang || ''); });
    var saved = '';
    try { saved = localStorage.getItem('so_cmd_voice') || ''; } catch (_) {}
    sel.innerHTML = '<option value="">en-GB Auto (British)</option>';
    gb.forEach(function (v) {
      var opt = document.createElement('option');
      opt.value = v.name;
      opt.textContent = v.name;
      if (v.name === saved) opt.selected = true;
      sel.appendChild(opt);
    });
  };
  var ttsAbort = null;
  SO.stopAudio = function () {
    if (ttsAbort) { try { ttsAbort.abort(); } catch (_) {} ttsAbort = null; }
    if (window.speechSynthesis) { try { window.speechSynthesis.cancel(); } catch (_) {} }
  };
  SO.speakBritish = function (text) {
    if (!text) return;
    SO.stopAudio();
    var ctrl = (typeof AbortController !== 'undefined') ? new AbortController() : null;
    ttsAbort = ctrl;
    var timer = ctrl ? setTimeout(function () { ctrl.abort(); }, 8000) : null;
    fetch('api/ai/router.php?route=commander/tts', {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ text: text }),
      signal: ctrl ? ctrl.signal : undefined
    }).then(function (r) { return r.ok ? r.json() : null; })
      .then(function (res) {
        if (timer) clearTimeout(timer);
        var spoken = (res && res.data && res.data.spoken_text) ? res.data.spoken_text : text;
        if (window.speechSynthesis && spoken) {
          var u = new SpeechSynthesisUtterance(spoken);
          u.lang = 'en-GB';
          u.pitch = 1.0;
          u.rate = 1.03;
          var v = SO.pickBritishVoice();
          if (v) u.voice = v;
          window.speechSynthesis.speak(u);
        }
      })
      .catch(function () {
        if (timer) clearTimeout(timer);
        if (window.speechSynthesis) {
          var u = new SpeechSynthesisUtterance(text);
          u.lang = 'en-GB';
          var v = SO.pickBritishVoice();
          if (v) u.voice = v;
          window.speechSynthesis.speak(u);
        }
      });
  };

  document.addEventListener('change', function (e) {
    var el = e.target;
    if (el && el.id === 'cmd-file-input') {
      var chip = document.getElementById('cmd-file-chip');
      var nameEl = document.getElementById('cmd-file-name');
      if (el.files && el.files.length > 0 && chip && nameEl) {
        nameEl.textContent = el.files[0].name;
        chip.hidden = false;
      } else if (chip) {
        chip.hidden = true;
      }
      return;
    }
    if (el && el.hasAttribute('data-cmd-voice-select')) {
      try { localStorage.setItem('so_cmd_voice', el.value || ''); } catch (_) {}
      return;
    }
    if (el && el.hasAttribute('data-auto-submit') && el.form) {
      el.form.submit();
    }
  });

  document.addEventListener('DOMContentLoaded', function () {
    Array.prototype.forEach.call(document.querySelectorAll('.dialog, .drawer'), function (n) { n.setAttribute('tabindex', '-1'); });
    Array.prototype.forEach.call(document.querySelectorAll('.overlay'), function (n) { n.setAttribute('aria-hidden', 'true'); });
    SO.populateBritishVoices();
    if (window.speechSynthesis && typeof window.speechSynthesis.onvoiceschanged !== 'undefined') {
      window.speechSynthesis.onvoiceschanged = SO.populateBritishVoices;
    }
    try {
      var cvBtn = document.getElementById('cmd-cloud-voice-toggle');
      if (cvBtn && localStorage.getItem('so_cmd_cloud_voice') === '1') {
        cvBtn.setAttribute('aria-pressed', 'true');
        cvBtn.textContent = 'Cloud Voice: On';
      }
      var ttsEl = document.getElementById('cmd-tts-toggle');
      var ttsOn = localStorage.getItem('so_cmd_tts') === '1';
      if (ttsEl && ttsOn) {
        ttsEl.setAttribute('aria-pressed', 'true');
        ttsEl.textContent = 'Speak Reply: On';
      }
      if (ttsOn && sessionStorage.getItem('so_cmd_pending_tts') === '1') {
        sessionStorage.removeItem('so_cmd_pending_tts');
        var replies = document.querySelectorAll('[data-spoken-reply]');
        var lastReply = replies.length ? replies[replies.length - 1].getAttribute('data-spoken-reply') : '';
        if (lastReply && SO.speakBritish) {
          setTimeout(function () { SO.speakBritish(lastReply); }, 150);
        }
      }
    } catch (_) {}
    try {
      var savedGrps = JSON.parse(localStorage.getItem('so_rail_groups') || '{}');
      Object.keys(savedGrps).forEach(function (gid) {
        if (!savedGrps[gid]) return;
        var gel = document.getElementById(gid);
        var gbtn = document.querySelector('[data-sidebar-group-toggle="' + gid + '"]');
        if (gel && !gel.querySelector('[aria-current="page"]')) {
          gel.classList.add('is-collapsed');
          if (gbtn) gbtn.setAttribute('aria-expanded', 'false');
        }
      });
    } catch (_) {}
    try {
      var savedTheme = localStorage.getItem('so_theme');
      var isDark = savedTheme === 'dark' || (!savedTheme && window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches);
      var themeBtn = document.querySelector('[data-theme-toggle]');
      if (themeBtn) {
        themeBtn.setAttribute('aria-pressed', isDark ? 'true' : 'false');
        themeBtn.title = isDark ? 'Switch to Light Mode' : 'Switch to Dark Mode';
      }
    } catch (_) {}
    try {
      var isMobile = window.matchMedia && window.matchMedia('(max-width: 720px)').matches;
      var navBtn = document.querySelector('[data-nav-toggle]');
      if (!isMobile && localStorage.getItem('so_rail_hidden') === '1') {
        document.body.classList.add('rail-hidden');
        if (navBtn) navBtn.setAttribute('aria-expanded', 'false');
      } else if (navBtn) {
        navBtn.setAttribute('aria-expanded', isMobile ? 'false' : 'true');
      }
    } catch (_) {}

    /* AI hotfix approval gate (only lock button when safety checks failed) */
    var hfCheck = document.getElementById('hf-confirm');
    var hfNote = document.getElementById('hf-note');
    var hfBtn = document.getElementById('hf-approve-btn');
    function syncApproveBtn() {
      if (!hfBtn) return;
      var blocked = hfBtn.hasAttribute('data-blocked');
      hfBtn.disabled = blocked;
    }
    if (hfBtn) {
      if (hfCheck) hfCheck.addEventListener('change', syncApproveBtn);
      if (hfNote) hfNote.addEventListener('input', syncApproveBtn);
      syncApproveBtn();
    }

    /* AI hotfix status polling (every 5s while drafting / rolling_out / verifying, paused when tab hidden) */
    var pollRoot = document.getElementById('hf-poll-root');
    if (pollRoot) {
      var hfId = pollRoot.getAttribute('data-poll-hotfix-id');
      var hfStatus = pollRoot.getAttribute('data-poll-status') || '';
      if (hfId && (hfStatus === 'drafting' || hfStatus === 'rolling_out' || hfStatus === 'verifying')) {
        setInterval(function () {
          if (document.hidden) return;
          fetch('api/v1/hotfix.php?action=get&id=' + encodeURIComponent(hfId), { credentials: 'same-origin' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (res) {
              if (res && res.status === 'success' && res.data && res.data.hotfix) {
                var hf = res.data.hotfix;
                if (hf.status !== hfStatus) {
                  window.location.reload();
                  return;
                }
                var stepEl = document.getElementById('hf-monitor-step');
                if (stepEl && hf.current_step) {
                  stepEl.textContent = hf.current_step;
                }
                var listEl = document.getElementById('hf-monitor-list');
                if (listEl && hf.activity_log_json) {
                  try {
                    var logs = JSON.parse(hf.activity_log_json);
                    if (Array.isArray(logs) && logs.length > 0) {
                      listEl.innerHTML = logs.slice().reverse().map(function (entry) {
                        var lvl = entry.level || 'info';
                        var cls = lvl === 'ok' ? 'ic-ok' : (lvl === 'error' ? 'ic-fail' : 'ic-warn');
                        var ts = (entry.ts || '').slice(11, 19);
                        return '<li><span class="' + cls + '">●</span><span><strong>' +
                          String(entry.step || 'step').replace(/</g, '&lt;') +
                          '</strong><span class="sub">' +
                          String(entry.message || '').replace(/</g, '&lt;') +
                          '</span></span><span class="dim nowrap mono">' + ts + '</span></li>';
                      }).join('');
                    }
                  } catch (_) {}
                }
              }
            })
            .catch(function () {});
        }, 5000);
      }
    }
  });

  /* ---- Friday tabs: show one pane group at a time (data-* only) ---- */
  function showFridayTab(name) {
    var tabs = document.querySelectorAll('[data-friday-tab]');
    Array.prototype.forEach.call(tabs, function (t) {
      t.setAttribute('aria-selected', t.getAttribute('data-friday-tab') === name ? 'true' : 'false');
    });
    Array.prototype.forEach.call(document.querySelectorAll('[data-friday-pane]'), function (p) {
      p.hidden = p.getAttribute('data-friday-pane') !== name;
    });
    Array.prototype.forEach.call(document.querySelectorAll('.cmd-grid'), function (g) {
      g.setAttribute('data-friday-view', name);
    });
  }
  document.addEventListener('click', function (e) {
    var t = e.target && e.target.closest ? e.target.closest('[data-friday-tab]') : null;
    if (!t) return;
    showFridayTab(t.getAttribute('data-friday-tab'));
  });
  document.addEventListener('DOMContentLoaded', function () {
    if (document.querySelector('[data-friday-tab]')) showFridayTab('chat');

    /* ---- API Key Vault, Router Health, Executive Pulse, Watchdog & Notifications ---- */
    var csrfMeta = document.querySelector('meta[name="csrf-token"]');
    var csrfTok = csrfMeta ? csrfMeta.getAttribute('content') || '' : '';
    function apiCall(route, method, body) {
      var opts = { method: method || 'GET', credentials: 'same-origin', headers: {} };
      if (csrfTok) opts.headers['X-CSRF-Token'] = csrfTok;
      if (method === 'POST') {
        opts.headers['Content-Type'] = 'application/json';
        var payload = body || {};
        if (csrfTok && !payload.csrf_token) payload.csrf_token = csrfTok;
        opts.body = JSON.stringify(payload);
      }
      return fetch('api/ai/router.php?route=' + route, opts).then(function (r) { return r.json(); });
    }
    function esc(s) {
      return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    // 1. Vault & Router Health inside #so-vault-root
    var vaultRoot = document.getElementById('so-vault-root');
    function loadVault() {
      if (!vaultRoot) return;
      Promise.all([
        apiCall('vault/list', 'GET'),
        apiCall('router/health', 'GET')
      ]).then(function (pair) {
        var vRes = pair[0], hRes = pair[1];
        if (!vRes || vRes.status !== 'success' || !vRes.data || !vRes.data.providers) return;
        var healthMap = {};
        ((hRes && hRes.data && hRes.data.health) || []).forEach(function (h) {
          healthMap[h.provider + ':' + h.key_id] = h;
        });
        var rows = vRes.data.providers.map(function (p) {
          var keysHtml = (p.keys || []).map(function (k) {
            var h = healthMap[p.provider + ':' + k.id];
            var st = h ? h.state : 'CLOSED';
            var stCls = st === 'CLOSED' ? 'pill-ok' : (st === 'OPEN' ? 'pill-crit' : 'pill-warn');
            var cd = (h && h.cooldown_until) ? ' · ' + esc(h.cooldown_until.slice(11, 19)) : '';
            return '<div class="btn-row" style="justify-content:space-between; padding:4px 0;">' +
              '<span class="mono">' + esc(k.key_preview) + ' <span class="dim">(' + esc(k.label) + ')</span> <span class="pill ' + stCls + '">' + esc(st) + cd + '</span></span>' +
              '<span class="btn-row">' +
                '<button type="button" class="btn btn-sm" data-vault-test="' + k.id + '">Test</button>' +
                '<button type="button" class="btn btn-sm btn-ghost" data-vault-toggle="' + k.id + '" data-en="' + (k.is_enabled ? '0' : '1') + '">' + (k.is_enabled ? 'Disable' : 'Enable') + '</button>' +
                '<button type="button" class="btn btn-sm btn-danger" data-vault-del="' + k.id + '">Del</button>' +
              '</span></div>';
          }).join('') || '<span class="dim">' + (p.env_key_set ? '.env key active' : 'No keys configured') + '</span>';
          return '<tr><td class="mono"><strong>' + esc(p.provider) + '</strong></td>' +
            '<td><button type="button" class="btn btn-sm ' + (p.is_enabled ? 'btn-primary' : 'btn-ghost') + '" data-prov-toggle="' + esc(p.provider) + '" data-en="' + (p.is_enabled ? '0' : '1') + '">' + (p.is_enabled ? 'Enabled' : 'Disabled') + '</button></td>' +
            '<td>' + keysHtml + '</td></tr>';
        }).join('');
        vaultRoot.innerHTML =
          '<div class="table-wrap"><table class="table"><thead><tr><th>Provider</th><th>State</th><th>Encrypted Keys &amp; Health</th></tr></thead><tbody>' + rows + '</tbody></table></div>' +
          '<form class="btn-row" id="so-vault-add-form" style="flex-wrap:wrap; gap:6px;">' +
            '<select class="select" name="provider" style="width:auto;"><option value="gemini">gemini</option><option value="groq">groq</option><option value="cerebras">cerebras</option><option value="openai">openai</option></select>' +
            '<input class="input mono" name="api_key" placeholder="API Key (stored encrypted)" required style="min-width:200px; flex:1;">' +
            '<input class="input" name="label" placeholder="Label" style="width:120px;">' +
            '<button type="submit" class="btn btn-sm btn-primary">Add Key</button>' +
          '</form>' +
          '<div class="btn-row" style="gap:6px;"><span class="dim mono" id="so-vault-msg"></span></div>';
      }).catch(function () {});
    }
    if (vaultRoot) loadVault();

    // 2. Executive Pulse
    function loadPulse() {
      var el = document.querySelector('[data-pulse-summary]');
      if (!el) return;
      apiCall('executive/pulse', 'GET').then(function (res) {
        if (!res || res.status !== 'success' || !res.data) return;
        var d = res.data;
        el.textContent = 'P1: ' + d.pillar_1_core.deployments_online + '/' + d.pillar_1_core.deployments_total +
          ' online · ' + d.pillar_1_core.open_errors + ' err · ' + d.pillar_1_core.open_tickets + ' tkt | ' +
          'P2: ' + (d.pillar_2_hotfix.stalled ? d.pillar_2_hotfix.stalled.length : 0) + ' stalled | ' +
          'P3: ' + d.pillar_3_workforce.agents_on_auto + '/' + d.pillar_3_workforce.agents_total + ' auto';
      }).catch(function () {});
    }
    loadPulse();

    // 3. Notifications polling (Browser Notification API + in-app toast fallback)
    var seenNotifs = {};
    function showToast(n) {
      var box = document.getElementById('so-toast-box');
      if (!box) {
        box = document.createElement('div');
        box.id = 'so-toast-box';
        box.style.cssText = 'position:fixed;bottom:16px;right:16px;z-index:9999;display:grid;gap:8px;max-width:360px;';
        document.body.appendChild(box);
      }
      if (document.getElementById('so-n-' + n.id)) return;
      var el = document.createElement('div');
      el.id = 'so-n-' + n.id;
      el.className = 'alert ' + (n.severity === 'critical' ? 'alert-danger' : 'alert-info');
      el.innerHTML = '<div><strong>' + esc(n.title) + '</strong><div class="cell-sub">' + esc(n.message) + '</div>' +
        '<div class="btn-row" style="margin-top:6px;">' +
          '<button type="button" class="btn btn-sm" data-notif-ack="' + n.id + '">Acknowledge</button>' +
          '<button type="button" class="btn btn-sm btn-ghost" data-notif-dismiss="' + n.id + '">Dismiss</button>' +
        '</div></div>';
      box.appendChild(el);
      if (typeof Notification !== 'undefined' && Notification.permission === 'granted' && n.status === 'unread') {
        try { new Notification(n.title, { body: n.message }); } catch (_) {}
      }
    }
    function pollNotifications() {
      if (document.hidden) return;
      apiCall('notifications&status=active&limit=5', 'GET').then(function (res) {
        if (!res || res.status !== 'success' || !res.data || !Array.isArray(res.data.notifications)) return;
        res.data.notifications.forEach(function (n) {
          if (!seenNotifs[n.id]) {
            seenNotifs[n.id] = true;
            showToast(n);
          }
        });
      }).catch(function () {});
    }
    if (document.getElementById('primary-rail')) {
      pollNotifications();
      setInterval(pollNotifications, 30000);
    }

    // Delegated click & submit handlers
    document.addEventListener('submit', function (e) {
      if (e.target && e.target.id === 'so-vault-add-form') {
        e.preventDefault();
        var fd = new FormData(e.target);
        apiCall('vault/keys/add', 'POST', {
          provider: fd.get('provider'),
          api_key: fd.get('api_key'),
          label: fd.get('label')
        }).then(function (r) {
          var m = document.getElementById('so-vault-msg');
          if (m) m.textContent = (r && r.status === 'success') ? 'Key added: ' + r.data.key_preview : (r && r.message) || 'Error';
          loadVault();
        });
      }
    });
    document.addEventListener('click', function (e) {
      var t = e.target && e.target.closest ? e.target.closest('button') : null;
      if (!t) return;
      if (t.hasAttribute('data-cmd-stop-audio')) { SO.stopAudio(); return; }
      if (t.hasAttribute('data-notif-perm')) {
        if (typeof Notification !== 'undefined') Notification.requestPermission();
        return;
      }
      if (t.hasAttribute('data-watchdog-run')) {
        t.disabled = true;
        apiCall('watchdog/run', 'POST', {}).then(function (r) {
          t.disabled = false;
          var m = document.getElementById('so-vault-msg');
          if (m && r && r.data) m.textContent = 'Watchdog: recovered ' + r.data.recovered_hotfixes.length + ' hotfix, ' + r.data.recovered_tasks.length + ' task(s).';
          loadPulse();
        });
        return;
      }
      if (t.hasAttribute('data-vault-test')) {
        var kid = Number(t.getAttribute('data-vault-test'));
        var m = document.getElementById('so-vault-msg');
        if (m) m.textContent = 'Testing key #' + kid + '…';
        apiCall('vault/keys/test', 'POST', { id: kid }).then(function (r) {
          if (m && r && r.data) m.textContent = r.data.ok ? ('Key OK (' + r.data.latency_ms + 'ms)') : ('Key failed: ' + (r.data.error || r.data.http_code));
        });
        return;
      }
      if (t.hasAttribute('data-vault-toggle')) {
        apiCall('vault/keys/toggle', 'POST', { id: Number(t.getAttribute('data-vault-toggle')), is_enabled: t.getAttribute('data-en') === '1' }).then(loadVault);
        return;
      }
      if (t.hasAttribute('data-vault-del')) {
        apiCall('vault/keys/delete', 'POST', { id: Number(t.getAttribute('data-vault-del')) }).then(loadVault);
        return;
      }
      if (t.hasAttribute('data-prov-toggle')) {
        apiCall('vault/providers/toggle', 'POST', { provider: t.getAttribute('data-prov-toggle'), is_enabled: t.getAttribute('data-en') === '1' }).then(loadVault);
        return;
      }
      if (t.hasAttribute('data-notif-ack')) {
        var aid = Number(t.getAttribute('data-notif-ack'));
        apiCall('notifications/ack', 'POST', { id: aid }).then(function () { var el = document.getElementById('so-n-' + aid); if (el) el.remove(); });
        return;
      }
      if (t.hasAttribute('data-notif-dismiss')) {
        var did = Number(t.getAttribute('data-notif-dismiss'));
        apiCall('notifications/dismiss', 'POST', { id: did }).then(function () { var el = document.getElementById('so-n-' + did); if (el) el.remove(); });
      }
    });
  });
})();

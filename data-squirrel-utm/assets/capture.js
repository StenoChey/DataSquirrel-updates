(function () {
  'use strict';
  var cfg = window.DataSquirrelUTM;
  if (!cfg || !window.URLSearchParams) return;
  // Deliberately no cookies, localStorage or background network calls.
  // Session-only attribution preserves navigation in this tab without a persistent identifier.
  var key = 'data_squirrel_first_touch_v1';
  var now = Date.now();
  var query = new URLSearchParams(window.location.search);
  var values = {};
  var found = false;
  (cfg.keys || []).forEach(function (name) {
    if (["landing_page", "referrer", "captured_at"].indexOf(name) !== -1) return;
    var v = query.get(name);
    if (v) { values[name] = v.trim().slice(0, 250); if (values[name]) found = true; }
  });
  function getStored() {
    try { return JSON.parse(sessionStorage.getItem(key) || 'null'); } catch (_) { return null; }
  }
  var existing = getStored();
  var active = existing && existing.expires > now && existing.values && typeof existing.values === 'object';
  var record = active ? existing : null;
  if (!record && found) {
    values.landing_page = location.origin + location.pathname;
    try {
      var ref = new URL(document.referrer);
      values.referrer = ref.origin + ref.pathname;
    } catch (_) { values.referrer = ''; }
    record = {
      values: values,
      captured_at: new Date(now).toISOString(),
      expires: now + 1 * 86400000
    };
    try { sessionStorage.setItem(key, JSON.stringify(record)); } catch (_) {}
  }
  if (!record) return;
  function put(form, name, value) {
    var el = Array.prototype.find.call(form.querySelectorAll('input[type="hidden"]'), function (input) {
      return input.name === name;
    });
    if (!el) { el = document.createElement('input'); el.type = 'hidden'; el.name = name; form.appendChild(el); }
    el.value = value;
  }
  function apply(form) {
    if (!form || !form.matches || !form.matches('form[id^="gform_"]')) return;
    // Form-only payload: the PHP pre-submission hook maps these to configured GF hidden fields.
    var map = (cfg.maps || {})[form.id.replace('gform_', '')] || {};
    Object.keys(map).forEach(function (key) {
      var value = key === 'captured_at' ? record.captured_at : record.values[key];
      if (!value) return;
      var field = form.querySelector('[name="input_' + Number(map[key]) + '"]');
      if (field) field.value = value;
    });
    var selectedValues = {};
    Object.keys(map).forEach(function (key) { if (record.values[key]) selectedValues[key] = record.values[key]; });
    if (Object.keys(map).length) put(form, '_data_squirrel_utm_payload', JSON.stringify({ values: selectedValues, captured_at: map.captured_at ? record.captured_at : '' }));
  }
  function applyAll(root) {
    if (root && root.matches) apply(root);
    if (root && root.querySelectorAll) Array.prototype.forEach.call(root.querySelectorAll('form[id^="gform_"]'), apply);
  }
  function render() { applyAll(document); }
  render();
  document.addEventListener('DOMContentLoaded', render);
  document.addEventListener('submit', function (e) { apply(e.target); }, true);
  document.addEventListener('gform/post_render', render);
  document.addEventListener('gform_page_loaded', render);
  if (window.jQuery) window.jQuery(document).on('gform_post_render gform_page_loaded', render);
  if (window.MutationObserver) {
    var observer = new MutationObserver(function (mutations) {
      mutations.forEach(function (m) {
        if (m.target.closest) apply(m.target.closest('form[id^="gform_"]'));
        Array.prototype.forEach.call(m.addedNodes, function (n) {
          if (n.nodeType === 1) applyAll(n);
        });
      });
    });
    observer.observe(document.documentElement, { childList: true, subtree: true });
  }
})();

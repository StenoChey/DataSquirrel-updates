document.addEventListener('DOMContentLoaded', function () {
  var print = document.getElementById('dsq-print');
  if (print) print.addEventListener('click', function () { window.print(); });

  // Capture tab: live status per row and quick select buttons.
  function refresh(row) {
    var box = row.querySelector('input[type="checkbox"]');
    var select = row.querySelector('select');
    var status = row.querySelector('[data-status]');
    row.classList.toggle('is-on', box.checked);
    select.disabled = !box.checked;
    if (!box.checked) { status.textContent = 'Off'; status.className = 'dsq-status is-off'; }
    else if (select.value) { status.textContent = 'Connected'; status.className = 'dsq-status is-ok'; }
    else { status.textContent = 'Added on save'; status.className = 'dsq-status is-new'; }
  }
  document.querySelectorAll('[data-dsq-form]').forEach(function (form) {
    var rows = form.querySelectorAll('.dsq-row');
    rows.forEach(function (row) {
      refresh(row);
      row.addEventListener('change', function () { refresh(row); });
    });
    form.querySelectorAll('[data-dsq-select]').forEach(function (button) {
      button.addEventListener('click', function () {
        var pick = button.getAttribute('data-dsq-select');
        var keys = pick === 'all' ? null : pick.split(',');
        rows.forEach(function (row) {
          var box = row.querySelector('input[type="checkbox"]');
          box.checked = keys === null || keys.indexOf(box.value) !== -1;
          refresh(row);
        });
      });
    });
    // Disabled selects are not submitted; enable them so saved field choices are kept.
    form.addEventListener('submit', function () { form.querySelectorAll('select').forEach(function (s) { s.disabled = false; }); });
  });

  // Squirrel Sync: field quick select, copy redirect URI, show the starting point again when the target changes.
  document.querySelectorAll('[data-dsq-checks]').forEach(function (button) {
    button.addEventListener('click', function () {
      var on = button.getAttribute('data-dsq-checks') === 'all';
      button.closest('form').querySelectorAll('input[name="columns[]"]').forEach(function (b) { b.checked = on; });
    });
  });
  document.querySelectorAll('[data-dsq-copy]').forEach(function (button) {
    button.addEventListener('click', function () {
      var text = document.getElementById(button.getAttribute('data-dsq-copy')).textContent;
      if (navigator.clipboard) navigator.clipboard.writeText(text).then(function () { button.textContent = 'Copied'; });
    });
  });
  document.querySelectorAll('.dsq-start[data-started]').forEach(function (set) {
    var form = set.closest('form');
    form.querySelectorAll('input[name="sheet"], input[name="tab"]').forEach(function (input) {
      var initial = input.value;
      input.addEventListener('input', function () { set.hidden = input.value === initial; });
    });
  });
});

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
});

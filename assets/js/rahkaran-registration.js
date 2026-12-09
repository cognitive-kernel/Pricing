(function () {
  'use strict';

  // Delegated binding works even when the registration view is injected or replaced.
  document.addEventListener('change', function (event) {
    const target = event.target;
    if (!(target instanceof HTMLInputElement)) return;

    const isMaster = target.id === 'select-all-registration-groups';
    const isGroup = target.matches('input[type="checkbox"][name="group_keys[]"]');
    if (!isMaster && !isGroup) return;

    const table = target.closest('table');
    if (!table) return;

    const master = table.querySelector('#select-all-registration-groups');
    if (!master) return;

    const boxes = Array.from(
      table.querySelectorAll('tbody input[type="checkbox"][name="group_keys[]"]:not(:disabled)')
    );

    if (isMaster) {
      boxes.forEach(function (box) {
        box.checked = target.checked;
      });
      master.indeterminate = false;
      return;
    }

    const selectedCount = boxes.filter(function (box) {
      return box.checked;
    }).length;

    master.checked = boxes.length > 0 && selectedCount === boxes.length;
    master.indeterminate = selectedCount > 0 && selectedCount < boxes.length;
  });
})();

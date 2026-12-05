(function () {
  'use strict';

  const selector = '.price-format';

  const normalize = (value) => String(value ?? '')
    .replace(/[٬,\s]/g, '')
    .replace(/[۰-۹]/g, (digit) => String('۰۱۲۳۴۵۶۷۸۹'.indexOf(digit)))
    .replace(/[٠-٩]/g, (digit) => String('٠١٢٣٤٥٦٧٨٩'.indexOf(digit)));

  function format(value) {
    const raw = normalize(value);
    if (!raw || !/^-?(?:\d+)?(?:\.\d*)?$/.test(raw)) return value;

    const negative = raw.startsWith('-');
    const unsigned = negative ? raw.slice(1) : raw;
    const parts = unsigned.split('.');
    const integer = (parts[0] || '0').replace(/^0+(?=\d)/, '');
    const grouped = integer.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    const fraction = (parts[1] || '').replace(/0+$/, '');

    return (negative ? '-' : '') + grouped + (fraction ? '.' + fraction : '');
  }

  document.addEventListener('focusin', (event) => {
    if (event.target.matches(selector)) {
      event.target.value = normalize(event.target.value);
    }
  });

  document.addEventListener('focusout', (event) => {
    if (event.target.matches(selector)) {
      event.target.value = format(event.target.value);
    }
  });

  document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!form.matches('form')) return;

    form.querySelectorAll(selector).forEach((input) => {
      input.value = normalize(input.value);
    });
  }, true);

  document.querySelectorAll(selector).forEach((input) => {
    input.value = format(input.value);
    input.inputMode = 'decimal';
    input.autocomplete = 'off';
  });

  window.PriceNumberFormat = { normalize, format };
})();

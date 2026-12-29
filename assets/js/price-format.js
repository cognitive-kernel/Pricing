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


  // Live grouped numeric inputs for the queue and bulk price forms.
  const liveSelector = '.price-format-live';
  const liveNormalize = (value) => {
    let raw = String(value ?? '')
      .replace(/[۰-۹]/g, (digit) => String('۰۱۲۳۴۵۶۷۸۹'.indexOf(digit)))
      .replace(/[٠-٩]/g, (digit) => String('٠١٢٣٤٥٦٧٨٩'.indexOf(digit)))
      .replace(/[٬,\s]/g, '')
      .replace(/٫/g, '.')
      .replace(/[^0-9.]/g, '');
    const dot = raw.indexOf('.');
    if (dot !== -1) raw = raw.slice(0, dot + 1) + raw.slice(dot + 1).replace(/\./g, '');
    return raw;
  };
  const liveFormat = (value) => {
    const raw = liveNormalize(value);
    if (!raw) return '';
    const parts = raw.split('.');
    const integer = (parts[0] || '0').replace(/^0+(?=\d)/, '');
    const grouped = integer.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    return grouped + (parts.length > 1 ? '.' + parts[1] : '');
  };
  document.addEventListener('input', (event) => {
    const input = event.target;
    if (!input.matches(liveSelector)) return;
    const before = input.value;
    const start = input.selectionStart ?? before.length;
    const prefix = liveFormat(before.slice(0, start));
    const formatted = liveFormat(before);
    input.value = formatted;
    input.setSelectionRange(Math.min(prefix.length, formatted.length), Math.min(prefix.length, formatted.length));
  });
  document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!form.matches('form')) return;
    form.querySelectorAll(liveSelector).forEach((input) => {
      input.value = liveNormalize(input.value);
    });
  }, true);
  document.querySelectorAll(liveSelector).forEach((input) => {
    input.value = liveFormat(input.value);
    input.inputMode = 'decimal';
    input.autocomplete = 'off';
  });

  window.PriceNumberFormat = { normalize, format };
})();

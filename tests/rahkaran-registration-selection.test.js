const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

class FakeInput {
  constructor({ id = '', name = '', checked = false, disabled = false } = {}) {
    this.id = id;
    this.name = name;
    this.type = 'checkbox';
    this.checked = checked;
    this.disabled = disabled;
    this.indeterminate = false;
    this.table = null;
  }
  closest(selector) { return selector === 'table' ? this.table : null; }
  matches(selector) {
    return selector === 'input[type="checkbox"][name="group_keys[]"]'
      && this.type === 'checkbox' && this.name === 'group_keys[]';
  }
}

class FakeTable {
  constructor() {
    this.master = new FakeInput({ id: 'select-all-registration-groups' });
    this.groups = [
      new FakeInput({ name: 'group_keys[]' }),
      new FakeInput({ name: 'group_keys[]' }),
      new FakeInput({ name: 'group_keys[]' }),
      new FakeInput({ name: 'group_keys[]', disabled: true })
    ];
    [this.master, ...this.groups].forEach(input => { input.table = this; });
  }
  querySelector(selector) {
    return selector === '#select-all-registration-groups' ? this.master : null;
  }
  querySelectorAll(selector) {
    if (selector !== 'tbody input[type="checkbox"][name="group_keys[]"]:not(:disabled)') return [];
    return this.groups.filter(input => !input.disabled);
  }
}

const listeners = {};
const document = {
  addEventListener(type, callback) { listeners[type] = callback; }
};
vm.runInNewContext(
  fs.readFileSync(__dirname + '/../assets/js/app.js', 'utf8'),
  { document, HTMLInputElement: FakeInput, Array, $: function () {} }
);
function change(input) { listeners.change({ target: input }); }

test('master checkbox selects and deselects every enabled group', () => {
  const table = new FakeTable();
  table.master.checked = true;
  change(table.master);
  assert.deepEqual(table.groups.map(box => box.checked), [true, true, true, false]);
  assert.equal(table.master.indeterminate, false);

  table.master.checked = false;
  change(table.master);
  assert.deepEqual(table.groups.map(box => box.checked), [false, false, false, false]);
  assert.equal(table.master.indeterminate, false);
});

test('individual group changes keep master checked and indeterminate states in sync', () => {
  const table = new FakeTable();
  table.groups[0].checked = true;
  change(table.groups[0]);
  assert.equal(table.master.checked, false);
  assert.equal(table.master.indeterminate, true);

  table.groups[1].checked = true;
  change(table.groups[1]);
  assert.equal(table.master.checked, false);
  assert.equal(table.master.indeterminate, true);

  table.groups[2].checked = true;
  change(table.groups[2]);
  assert.equal(table.master.checked, true);
  assert.equal(table.master.indeterminate, false);

  table.groups[1].checked = false;
  change(table.groups[1]);
  assert.equal(table.master.checked, false);
  assert.equal(table.master.indeterminate, true);
});

test('disabled groups are excluded from the master selection state', () => {
  const table = new FakeTable();
  table.groups[3].checked = true;
  table.master.checked = true;
  change(table.master);
  assert.equal(table.groups[3].checked, true);
  assert.equal(table.master.checked, true);
});

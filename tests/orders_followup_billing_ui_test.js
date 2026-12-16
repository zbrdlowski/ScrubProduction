const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../includes/orders.php'), 'utf8');
const match = source.match(/^  function applyFollowupTypeState\(\$panel\) \{.*?^  }/ms);
assert.ok(match, 'Follow-up UI function exists');
class Element {
  constructor() { this.value = ''; this.content = ''; this.props = {}; this.attrs = {}; this.fields = new Map(); this.hidden = false; this.classes = new Set(); }
  find(selector) { if (!this.fields.has(selector)) this.fields.set(selector, new Element()); return this.fields.get(selector); }
  val(value) { if (!arguments.length) return this.value; this.value = value; return this; }
  text(value) { if (!arguments.length) return this.content; this.content = value; return this; }
  prop(name, value) { if (arguments.length === 1) return this.props[name]; this.props[name] = value; return this; }
  attr(name, value) { if (arguments.length === 1) return this.attrs[name]; this.attrs[name] = value; return this; }
  addClass(names) { names.split(' ').forEach(name => this.classes.add(name)); return this; }
  removeClass(names) { names.split(' ').forEach(name => this.classes.delete(name)); return this; }
  show() { this.hidden = false; return this; }
  hide() { this.hidden = true; return this; }
  is(selector) { assert.equal(selector, ':checked'); return !!this.props.checked; }
}
const context = {
  applyFollowupSplitItemState: () => {},
  followupSplitAllowed: () => true,
  followupSplitSourceTotalQty: () => 2,
  followupSplitSelectedQty: () => 1,
};
vm.createContext(context);
vm.runInContext(match[0], context);

for (const isEu of [true, false]) {
  const panel = new Element().attr('data-followup-eu-shipping', isEu ? '1' : '0');
  const field = name => panel.find('.followup-' + name);
  const select = type => { field('type-select').val(type); context.applyFollowupTypeState(panel); };
  // Repeated transitions exercise hidden fields and locked checkbox state.
  for (const previousType of ['REPEAT', 'SPLIT', 'CRASH']) {
    select(previousType);
    field('do-not-invoice').prop('checked', !isEu);
    select('WARRANTY');
    assert.equal(field('do-not-invoice').prop('checked'), isEu);
    assert.equal(field('do-not-invoice').prop('disabled'), true);
    assert.equal(field('do-not-invoice-wrap').hidden, !isEu);
    assert.equal(field('ddp-state').hidden, isEu);
    assert.equal(field('split-invoice-state').hidden, true);
    assert.equal(field('invoice-state').text(), isEu ? 'Do not invoice' : 'DDP 5.00 EUR');
    assert.equal(field('invoice-state').classes.has(isEu ? 'bg-danger' : 'bg-info'), true);
    assert.match(field('hint').text(), isEu ? /without an invoice or Customs \/ DDP charge/ : /invoiceable DDP order.*5\.00 EUR/);
    select(previousType);
    assert.equal(field('ddp-state').hidden, true, 'Leaving warranty clears DDP hint');
    if (previousType === 'SPLIT') {
      assert.equal(field('invoice-state').text(), isEu ? 'Do not invoice' : 'Invoice 5.00 EUR');
      assert.equal(field('do-not-invoice').prop('disabled'), true);
    } else {
      assert.equal(field('invoice-state').text(), 'Standard invoicing');
      assert.equal(field('do-not-invoice').prop('disabled'), false);
      field('do-not-invoice').prop('checked', true);
      context.applyFollowupTypeState(panel);
      assert.equal(field('invoice-state').text(), 'Do not invoice', 'Manual billing remains editable');
    }
  }
}
console.log('orders_followup_billing_ui: EU/non-EU warranty billing and type transitions passed');

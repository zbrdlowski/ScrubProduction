const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const source = fs.readFileSync(path.join(__dirname, '../scripts/orders/order_detail_actions.js'), 'utf8');
const handlers = new Map();
const elements = new Map();
const requests = [];
const alerts = [];
const refreshes = [];
class Element {
  constructor(html = '') { this.html = html; this.length = 1; this.value = ''; this.content = ''; this.attrs = {}; this.props = {}; this.fields = new Map(); this.classes = new Set(); }
  find(selector) { if (!this.fields.has(selector)) this.fields.set(selector, new Element()); return this.fields.get(selector); }
  val(value) { if (arguments.length === 0) return this.value; this.value = String(value); return this; }
  text(value) { if (arguments.length === 0) return this.content; this.content = value; return this; }
  attr(name, value) { if (arguments.length === 1) return this.attrs[name]; this.attrs[name] = value; return this; }
  data(name) { return this.attrs['data-' + name]; }
  prop(name, value) { if (arguments.length === 1) return this.props[name]; this.props[name] = value; return this; }
  addClass(name) { this.classes.add(name); return this; }
  removeClass(name) { this.classes.delete(name); return this; }
  appendTo() { const id = this.attrs.id || (this.html.match(/id="([^"]+)"/) || [])[1]; if (id) elements.set('#' + id, this); return this; }
  closest() { return elements.get('#orderFinancialAdjustmentModal'); }
  hide() { this.hidden = true; return this; }
  show() { this.hidden = false; return this; }
  trigger() { return this; }
  select() { return this; }
  off() { return this; }
  on(event, selector, handler) { handlers.set(event + ' ' + selector, handler); return this; }
}
const document = new Element();
const $ = (value, attrs) => {
  if (value instanceof Element) return value;
  if (typeof value === 'string' && value.startsWith('<')) { const element = new Element(value); Object.assign(element.attrs, attrs); return element; }
  if (elements.has(value)) return elements.get(value);
  const empty = new Element(); empty.length = 0; return empty;
};
$.ajax = request => requests.push(request);
const context = {$, document, Number, setTimeout: fn => fn(), alert: message => alerts.push(message), console,
  refreshFinancialOrderDetail: id => refreshes.push(id)};
vm.createContext(context);
for (const name of ['normalizeFinancialAmountInput', 'isValidFinancialAmount', 'ensureFinancialAdjustmentModal',
  'updateFinancialAdjustmentEffectLabels', 'closeFinancialAdjustmentModal']) {
  const match = source.match(new RegExp('^  function ' + name + '\\b.*?^  }', 'ms'));
  assert.ok(match, name);
  vm.runInContext(match[0], context);
}
const start = source.indexOf('    .off("click.openFinancialAdjustment"');
const end = source.indexOf('  // The financial card is replaced', start);
assert.ok(start > 0 && end > start);
vm.runInContext('$(document)\n' + source.slice(start, end), context);
const button = new Element().attr('data-order-id', 42);
const open = () => handlers.get('click.openFinancialAdjustment .btn-add-financial-adjustment').call(button, {preventDefault() {}, stopPropagation() {}});
open();
const modal = elements.get('#orderFinancialAdjustmentModal');
const field = name => modal.find('.order-financial-adjustment-' + name);
assert.match(modal.html, /<option value="0">Payment for items already in the order/);
assert.match(modal.html, /<option value="1">Extra charge without an item/);
assert.equal(field('effect').val(), '0');
assert.match(field('effect-help').text(), /keeps the order value unchanged/);
const save = () => handlers.get('click.saveFinancialAdjustment .order-financial-adjustment-save').call(field('save'));
field('gateway').val('PayPal');
field('reference').val('ORIGINAL-REFERENCE');
field('purpose').val('Plastics kit + Fitting');
field('amount').val('252,80');
save();
assert.equal(requests.length, 1);
assert.equal(requests[0].data.affects_order_total, '0');
assert.equal(requests[0].data.reference, 'ORIGINAL-REFERENCE');
assert.equal(requests[0].data.amount, '252,80');
assert.equal(field('save').prop('disabled'), true);
requests[0].success({ok: true});
assert.equal(modal.classes.has('is-open'), false);
assert.equal(refreshes[0], '42');
open();
assert.equal(field('effect').val(), '0');
assert.equal(field('reference').val(), '');
field('effect').val('1');
field('gateway').val('Bank Transfer');
field('reference').val('SHIPPING-REFERENCE');
field('purpose').val('Extra shipping');
field('amount').val('15');
save();
assert.equal(requests[1].data.affects_order_total, '1');
requests[1].success({ok: false, error: 'Migration required'});
assert.equal(field('error').text(), 'Migration required');
assert.equal(field('save').prop('disabled'), false);
assert.equal(modal.classes.has('is-open'), true);
field('type').val('REFUND');
field('purpose').val('');
handlers.get('change.financialAdjustmentType .order-financial-adjustment-type').call(field('type'));
assert.equal(field('purpose').val(), 'Refund');
assert.match(field('effect').find('option[value="0"]').text(), /Refund only/);
assert.match(field('effect').find('option[value="1"]').text(), /reduce order value/);
field('effect').val('0');
save();
assert.equal(requests[2].data.type, 'REFUND');
assert.equal(requests[2].data.affects_order_total, '0');
requests[2].error({responseText: ''});
assert.equal(field('save').prop('disabled'), false);
assert.equal(modal.classes.has('is-open'), true);
field('amount').val('-5');
save();
assert.equal(requests.length, 3, 'Negative input still rejected; server applies refund sign');
const edit = new Element().attr('data-id', 123).attr('data-original-value', '1').val('0');
const changeEffect = () => handlers.get('change.financialAdjustmentEffect .order-financial-adjustment-effect-edit').call(edit);
changeEffect();
assert.equal(requests[3].data.id, 123);
assert.equal(requests[3].data.affects_order_total, '0');
assert.equal(edit.prop('disabled'), true);
requests[3].success({ok: true, order_id: 42});
assert.equal(edit.attr('data-original-value'), '0');
assert.equal(edit.prop('disabled'), false);
assert.equal(refreshes[1], 42);
edit.val('1');
changeEffect();
requests[4].success({ok: false, error: 'No permission'});
assert.equal(edit.val(), '0');
assert.equal(edit.prop('disabled'), false);
assert.equal(alerts[0], 'No permission');
edit.val('1');
changeEffect();
requests[5].error();
assert.equal(edit.val(), '0');
assert.equal(edit.prop('disabled'), false);
assert.equal(refreshes.length, 2);
console.log('orders_financial_payment_effect_ui: form defaults, payments, extra charges, refunds, reclassification and failure recovery passed');

/*
 * Prices a basket on the till, online or offline. Same calculation as App\Services\OrderPricer
 * and TaxService: whole pence, percentages in hundredths. PricingParityTest compares the two.
 */
(function (root) {
  const sum = (rows, key) => rows.reduce((total, row) => total + row[key], 0);
  const byId = (rows, id) => rows.find((row) => row.id === id);
  const fail = (message, reason = 'rejected') => Object.assign(new Error(message), { reason });
  const unavailable = (message = 'Something in this order is no longer on the menu.') => fail(message, 'unavailable');

  // Shares pence by weight; leftover pennies go to the largest remainders.
  function apportion(pence, weights) {
    if (!weights.length) return [];
    let total = weights.reduce((a, b) => a + b, 0);
    if (total === 0) { weights = weights.map(() => 1); total = weights.length; }
    const shares = weights.map((w) => Math.floor((pence * w) / total));
    const order = weights.map((w, i) => [(pence * w) % total, i]).sort((a, b) => b[0] - a[0] || a[1] - b[1]);
    let left = pence - shares.reduce((a, b) => a + b, 0);
    for (const [, i] of order) { if (left-- <= 0) break; shares[i] += 1; }
    return shares;
  }

  const ruleAmount = (rule, base) => (rule.type === 'percent' ? Math.floor((2 * base * rule.value + 10000) / 20000) : rule.value);

  function split(amount, rate, includesVat) {
    const divisor = includesVat ? 10000 + rate : 10000;
    const vat = Math.floor((2 * amount * rate + divisor) / (2 * divisor));
    return includesVat ? { net: amount - vat, vat, gross: amount } : { net: amount, vat, gross: amount + vat };
  }

  function pickModifiers(catalog, item, chosen = []) {
    const ids = [...new Set(chosen)];
    const picked = [];
    for (const groupId of item.groups) {
      const group = byId(catalog.groups, groupId);
      if (!group) continue;
      const mine = group.modifiers.filter((m) => ids.includes(m.id));
      if (mine.length < group.min) throw fail(`Choose at least ${group.min} from "${group.name}" for ${item.name}.`);
      if (group.max !== null && mine.length > group.max) throw fail(`Choose no more than ${group.max} from "${group.name}" for ${item.name}.`);
      picked.push(...mine);
    }
    if (picked.length !== ids.length) throw unavailable();
    return picked;
  }

  const makeLine = (item, type, quantity, unit, amount, modifiers, notes) => ({
    type, item_id: item.id, name: item.name, quantity, unit_price: unit, amount, rate: item.rate, tax_name: item.tax_name, modifiers,
    allergens: [...new Set([...item.allergens, ...modifiers.flatMap((m) => m.allergens)])], notes: notes || null, components: [],
  });

  function mealLine(catalog, meal, row, type) {
    const parts = meal.slots.map((slot) => {
      const choice = (row.choices || []).find((c) => c.slot_id === slot.id);
      if (!choice) throw fail(`Choose "${slot.name}" for ${meal.name}.`);
      const option = slot.options.find((o) => o.item_id === choice.item_id);
      const item = byId(catalog.items, choice.item_id);
      if (!option || !item) throw unavailable();
      const modifiers = pickModifiers(catalog, item, choice.modifiers);
      return { item, modifiers, perMeal: slot.quantity, extra: option.upcharge + sum(modifiers, 'price') * slot.quantity };
    });
    if (!parts.length) throw unavailable();

    const shares = apportion(meal[type], parts.map((p) => p.item[type] * p.perMeal));
    const components = parts.map((p, i) => {
      const quantity = p.perMeal * row.quantity;
      const amount = (shares[i] + p.extra) * row.quantity;
      return makeLine(p.item, 'component', quantity, Math.floor((2 * amount + quantity) / (2 * quantity)), amount, p.modifiers, null);
    });
    const unit = meal[type] + sum(parts, 'extra');
    return { ...makeLine(meal, 'combo', row.quantity, unit, unit * row.quantity, [], row.notes), rate: null, tax_name: null, allergens: [], components };
  }

  function price(catalog, cart) {
    const type = cart.order_type;
    const lines = cart.items.map((row) => {
      const item = byId(catalog.items, row.item_id);
      if (!item) throw unavailable();
      if (item.type === 'combo') return mealLine(catalog, item, row, type);
      const modifiers = pickModifiers(catalog, item, row.modifiers);
      const unit = item[type] + sum(modifiers, 'price');
      return makeLine(item, 'item', row.quantity, unit, unit * row.quantity, modifiers, row.notes);
    });
    const taxable = lines.flatMap((line) => (line.components.length ? line.components : [line]));

    let discount = null;
    if (cart.discount_id) {
      discount = byId(catalog.discounts, cart.discount_id);
      if (!discount) throw unavailable('That discount is no longer available.');
    }

    const totals = { net: 0, vat: 0, gross: 0 };
    const rates = new Map();
    const add = (parts, rate) => {
      if (!rates.has(rate)) rates.set(rate, { rate, net: 0, vat: 0, gross: 0 });
      for (const key of ['net', 'vat', 'gross']) { totals[key] += parts[key]; rates.get(rate)[key] += parts[key]; }
    };

    const subtotal = sum(taxable, 'amount');
    const off = discount ? Math.min(subtotal, ruleAmount(discount, subtotal)) : 0;
    const shares = apportion(off, taxable.map((line) => line.amount));
    taxable.forEach((line, i) => {
      const parts = split(line.amount - shares[i], line.rate, catalog.prices_include_vat);
      add(parts, line.rate);
      Object.assign(line, { discount: shares[i], ...parts });
    });
    for (const line of lines) {
      if (line.components.length) for (const key of ['discount', 'net', 'vat', 'gross']) line[key] = sum(line.components, key);
    }

    const fees = catalog.fees
      .filter((fee) => ['both', type].includes(fee.applies_to) && (fee.automatic || (cart.fee_ids || []).includes(fee.id)))
      .map((fee) => {
        const parts = split(ruleAmount(fee, subtotal - off), fee.rate, catalog.prices_include_vat);
        add(parts, fee.rate);
        return { id: fee.id, name: fee.name, rate: fee.rate, ...parts };
      });

    return {
      lines, discount_id: discount ? discount.id : null, discount_name: discount ? discount.name : null, fees, subtotal, discount: off,
      fees_total: sum(fees, 'gross'), net: totals.net, vat: totals.vat, total: totals.gross,
      vat_lines: [...rates.values()].sort((a, b) => b.rate - a.rate),
    };
  }

  const api = { price, apportion };
  if (typeof module !== 'undefined' && module.exports) module.exports = api;
  else root.usfmsPricing = api;
})(typeof window === 'undefined' ? globalThis : window);

/* Receipts, kitchen tickets and shift reports for 80mm paper. Used by the POS and the back office. */
(() => {
  if (window.usfmsPrint) return;
  const esc = (value) => String(value ?? '').replace(/[&<>"']/g, (c) => `&#${c.charCodeAt(0)};`);
  const money = (pence) => `${pence < 0 ? '-' : ''}£${(Math.abs(pence) / 100).toFixed(2)}`;
  const rate = (hundredths) => `${hundredths / 100}%`;
  const row = (left, right, cls = '') => `<div class="row ${cls}"><span>${esc(left)}</span><span>${esc(right)}</span></div>`;
  const line = '<hr>';

  const css = `@page{size:80mm auto;margin:0}*{box-sizing:border-box}body{margin:0;color:#000;background:#fff;font:12px/1.4 Arial,Helvetica,sans-serif}
    .paper{width:80mm;padding:4mm;margin:0 auto}.paper+.paper{break-before:page}.c{text-align:center}.b{font-weight:700}.big{font-size:16px}.huge{font-size:26px}
    .row{display:flex;justify-content:space-between;gap:8px}.row span:last-child{white-space:nowrap}.sub{padding-left:12px;font-size:11px}hr{border:0;border-top:1px dashed #000;margin:6px 0}
    table{width:100%;border-collapse:collapse;font-size:11px}td,th{text-align:right;padding:1px 0}td:first-child,th:first-child{text-align:left}.note{border:1px solid #000;padding:3px 5px;margin:3px 0;font-weight:700}`;
  const page = (...papers) => `<!DOCTYPE html><html lang="en-GB"><head><meta charset="utf-8"><title>Print</title><style>${css}</style></head><body>${papers.map((p) => `<div class="paper">${p}</div>`).join('')}</body></html>`;

  // Who an online order is for. Till sales have none.
  const customer = (r) => (r.online ? `${line}<div class="b">${esc(r.online.name)}</div><div>${esc(r.online.phone)}</div>${r.online.address ? `<div>${esc(r.online.address)}</div>` : ''}
    ${r.online.delivery_notes ? `<div>${esc(r.online.delivery_notes)}</div>` : ''}${row(r.online.address ? 'Deliver by' : 'Ready by', r.online.due, 'b')}` : '');

  function receipt(r) {
    const items = r.lines.map((l) => [
      row(`${l.quantity} x ${l.name}`, money(l.amount)),
      ...l.modifiers.map((m) => `<div class="sub">${esc(m)}</div>`),
      ...l.components.flatMap((c) => [`<div class="sub">${c.quantity} x ${esc(c.name)}</div>`, ...c.modifiers.map((m) => `<div class="sub">&nbsp;&nbsp;${esc(m)}</div>`)]),
    ].join('')).join('');
    const status = { unpaid: 'NOT PAID', refunded: 'REFUNDED', partially_refunded: 'PARTLY REFUNDED' }[r.payment_status];

    return `<div class="c"><div class="b big">${esc(r.business)}</div><div>${esc(r.shop)}</div><div>${esc(r.address).replace(/\r?\n/g, '<br>')}</div>
      <div>${esc(r.postcode)}</div>${r.phone ? `<div>Tel ${esc(r.phone)}</div>` : ''}${r.vat_number ? `<div>VAT No. ${esc(r.vat_number)}</div>` : ''}</div>${line}
      ${row('Order', r.order_no, 'b')}${row('Type', r.order_type)}${row('Date', r.time)}${r.cashier ? row('Served by', r.cashier) : ''}${customer(r)}${line}${items}${line}
      ${row(r.prices_include_vat ? 'Subtotal' : 'Subtotal (ex VAT)', money(r.subtotal))}
      ${r.discount ? row(`Discount: ${r.discount_name}`, money(-r.discount)) : ''}${r.fees.map((f) => row(f.name, money(f.amount))).join('')}
      ${row('Net', money(r.net))}${row('VAT', money(r.vat))}${row('TOTAL', money(r.total), 'b big')}${line}
      <table><tr><th>VAT rate</th><th>Net</th><th>VAT</th><th>Gross</th></tr>${r.vat_lines.map((v) => `<tr><td>${rate(v.rate)}</td><td>${money(v.net)}</td><td>${money(v.vat)}</td><td>${money(v.gross)}</td></tr>`).join('')}</table>${line}
      ${r.payments.map((p) => (p.method === 'cash' ? row('Cash', money(p.tendered ?? p.amount)) + (p.change ? row('Change', money(p.change)) : '') : row(p.method === 'online' ? 'Paid online' : 'Card', money(p.amount)))).join('')}
      ${r.refunds.map((f) => row(`Refund (${f.method}) ${f.time}`, money(-f.amount)) + (f.by ? `<div class="sub">by ${esc(f.by)}</div>` : '')).join('')}
      ${status ? `<div class="c b big">${status}</div>` : ''}${r.footer ? `${line}<div class="c">${esc(r.footer)}</div>` : ''}`;
  }

  function ticket(r) {
    const item = (l, cls = 'b big') => `<div class="${cls}">${l.quantity} x ${esc(l.name)}</div>${l.modifiers.map((m) => `<div class="sub b">${esc(m)}</div>`).join('')}
      ${l.allergens.length ? `<div class="sub">Contains: ${esc(l.allergens.join(', '))}</div>` : ''}${l.notes ? `<div class="note">${esc(l.notes)}</div>` : ''}`;
    return `<div class="c b">KITCHEN</div><div class="c b huge">${esc(r.order_no)}</div><div class="c b big">${esc(r.order_type)}</div><div class="c">${esc(r.time)}</div>${customer(r)}${line}
      ${r.lines.map((l) => item(l) + l.components.map((c) => `<div style="padding-left:10px">${item(c, 'b')}</div>`).join('')).join(line)}${r.notes ? `${line}<div class="note big">${esc(r.notes)}</div>` : ''}`;
  }

  function shift(s) {
    const p = (value) => `${String(value).startsWith('-') ? '-' : ''}£${String(value).replace('-', '')}`;
    return `<div class="c"><div class="b big">${s.type} REPORT</div><div>${esc(s.shop)}</div><div>${esc(s.till)}</div></div>${line}
      ${row('Opened', s.opened)}${s.closed ? row('Closed', s.closed) : ''}${row('Printed', s.printed)}${line}
      ${row('Orders', s.orders)}${row('Sales', p(s.gross), 'b')}${row('Net', p(s.net))}${row('VAT', p(s.vat))}${row('Discounts given', p(s.discounts))}${row('Service fees', p(s.fees))}${line}
      <table><tr><th>VAT rate</th><th>Net</th><th>VAT</th><th>Gross</th></tr>${s.vat_lines.map((v) => `<tr><td>${Number(v.rate)}%</td><td>${p(v.net)}</td><td>${p(v.vat)}</td><td>${p(v.gross)}</td></tr>`).join('')}</table>${line}
      ${row('Cash sales', p(s.cash_sales))}${row('Card sales', p(s.card_sales))}${row('Cash refunds', p(s.cash_refunds))}${row('Card refunds', p(s.card_refunds))}${Number(s.online_refunds) ? row('Refunds of online payments', p(s.online_refunds)) : ''}${Number(s.kiosk_refunds) ? row('Refunds of kiosk cards', p(s.kiosk_refunds)) : ''}${line}
      ${row('Opening cash', p(s.opening_cash))}${row('Cash paid in', p(s.paid_in))}${row('Cash paid out', p(s.paid_out))}${row('Expected in drawer', p(s.expected_cash), 'b')}
      ${s.actual_cash !== null ? row('Counted', p(s.actual_cash), 'b') + row('Difference', p(s.difference), 'b') : ''}
      ${(s.tips || []).length ? line + '<b>Driver tips paid online</b>' + s.tips.map((t) => row(`${t.name} (${t.orders})`, p(t.total))).join('') + '<div>For the whole shop. Not in sales or the drawer.</div>' : ''}
      ${(s.refunds || []).length ? line + '<b>Refunds made</b>' + s.refunds.map((f) => row(`${f.order_no} (${f.method}) ${f.time}`, p(f.amount)) + `<div class="sub">${esc(f.by ?? 'Unknown')}: ${esc(f.reason)}</div>`).join('') : ''}
      ${s.unpaid_orders ? line + row(`Unpaid orders (${s.unpaid_orders})`, p(s.unpaid_total)) : ''}
      ${s.cashiers.length ? line + s.cashiers.map((c) => row(`${c.name ?? 'Unknown'} (${c.orders})`, p(c.total))).join('') : ''}${s.notes ? `${line}<div>${esc(s.notes)}</div>` : ''}`;
  }

  window.usfmsPrint = { page, receipt, ticket, shift, money };

  // Back office: $dispatch('print-preview', { html }) shows a document in the shared preview modal.
  document.addEventListener('alpine:init', () => {
    Alpine.data('printPreview', () => ({
      html: '',
      show(kind, data) {
        this.html = page(window.usfmsPrint[kind](data));
        window.dispatchEvent(new CustomEvent('open-modal', { detail: { id: 'print-preview' } }));
      },
      print() { this.$refs.paper.contentWindow.print(); },
    }));
  });
})();

import http from 'node:http';
import { pool } from './db.js';
import { revenue } from './report.js';

const money = (cents) => '$' + Math.round(cents / 100).toLocaleString('en-US');
const escape = (text) =>
    String(text).replace(
        /[&<>"]/g,
        (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c],
    );

const theme = `
  --bg: #f6f4f0; --panel: #ffffff; --ink: #1c1917; --muted: #78716c; --line: #e7e5e4;
  --accent: #b45309; --accent-soft: #fef3c7; --bar: #d97706; --bar-soft: #fde68a;`;

async function page() {
    const { rows: orders } = await pool.query(
        'select * from orders order by placed_at desc',
    );
    const days = [...Array(14)].map((_, i) => {
        const date = new Date(Date.now() - (13 - i) * 86400000)
            .toISOString()
            .slice(0, 10);
        return {
            date,
            cents: revenue(
                orders.filter(
                    (o) => o.placed_at.toISOString().slice(0, 10) === date,
                ),
            ),
        };
    });
    const peak = Math.max(...days.map((d) => d.cents));
    const total = revenue(orders);
    const paid = orders.filter((o) => o.status === 'paid');
    const cards = [
        ['Revenue · 30 days', money(total)],
        ['Orders', paid.length.toLocaleString('en-US')],
        ['Average order', money(total / paid.length)],
    ];

    return `<!doctype html><html><head><meta charset="utf-8"><title>Roastery · Orders</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
  :root {${theme} }
  * { box-sizing: border-box; }
  body { margin: 0; background: var(--bg); color: var(--ink); font: 15px/1.45 ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif; }
  header { display: flex; align-items: center; gap: 12px; padding: 22px 40px; border-bottom: 1px solid var(--line); background: var(--panel); }
  .logo { width: 30px; height: 30px; border-radius: 9px; background: var(--accent); display: grid; place-items: center; color: #fff; font-weight: 800; }
  header b { font-size: 17px; letter-spacing: -.01em; }
  nav { margin-left: 28px; display: flex; gap: 22px; color: var(--muted); }
  nav span:first-child { color: var(--ink); font-weight: 600; }
  main { padding: 34px 40px; }
  h1 { margin: 0 0 22px; font-size: 26px; letter-spacing: -.02em; }
  .cards { display: grid; grid-template-columns: repeat(${cards.length}, 1fr); gap: 16px; }
  .card { background: var(--panel); border: 1px solid var(--line); border-radius: 14px; padding: 18px 20px; }
  .card small { color: var(--muted); font-size: 13px; }
  .card div { font-size: 30px; font-weight: 700; letter-spacing: -.02em; margin-top: 4px; font-variant-numeric: tabular-nums; }
  .grid { display: grid; grid-template-columns: 1.15fr 1fr; gap: 16px; margin-top: 16px; }
  .panel { background: var(--panel); border: 1px solid var(--line); border-radius: 14px; padding: 18px 20px; display: flex; flex-direction: column; }
  .panel h2 { margin: 0 0 14px; font-size: 14px; color: var(--muted); font-weight: 600; }
  .bars { display: flex; align-items: flex-end; gap: 10px; flex: 1; min-height: 220px; }
  .bars i { flex: 1; border-radius: 6px 6px 2px 2px; background: linear-gradient(var(--bar), var(--bar-soft)); }
  table { width: 100%; border-collapse: collapse; font-size: 14px; }
  td { padding: 9px 0; border-top: 1px solid var(--line); }
  td:last-child { text-align: right; font-variant-numeric: tabular-nums; }
  .tag { font-size: 12px; padding: 2px 8px; border-radius: 99px; background: var(--accent-soft); color: var(--accent); margin-left: 8px; }
  .muted { color: var(--muted); font-size: 13px; }
</style></head><body>
<header><div class="logo">R</div><b>Roastery</b><nav><span>Orders</span><span>Customers</span><span>Coffees</span><span>Invoices</span></nav></header>
<main>
  <h1>Orders</h1>
  <section class="cards">${cards.map(([label, value]) => `<div class="card"><small>${label}</small><div>${value}</div></div>`).join('')}</section>
  <section class="grid">
    <div class="panel"><h2>Revenue · last 14 days</h2><div class="bars">${days.map((d) => `<i style="height:${Math.max(4, (d.cents / peak) * 100)}%"></i>`).join('')}</div></div>
    <div class="panel"><h2>Latest orders</h2><table>${orders
        .slice(0, 7)
        .map(
            (o) =>
                `<tr><td>${escape(o.customer)}${o.status === 'refunded' ? '<span class="tag">refunded</span>' : ''}<div class="muted">${escape(o.product)}</div></td><td>${money(o.total_cents)}</td></tr>`,
        )
        .join('')}</table></div>
  </section>
</main></body></html>`;
}

http.createServer(async (request, response) => {
    try {
        response
            .writeHead(200, { 'content-type': 'text/html; charset=utf-8' })
            .end(await page());
    } catch (error) {
        response
            .writeHead(500, { 'content-type': 'text/plain' })
            .end(String(error.stack));
    }
}).listen(process.env.PORT ?? 3000, '0.0.0.0', () =>
    console.log(`Roastery is on port ${process.env.PORT ?? 3000}`),
);

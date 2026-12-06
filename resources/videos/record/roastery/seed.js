import { pool } from './db.js';

await pool.query(`create table if not exists orders (
  id serial primary key, customer text not null, product text not null,
  total_cents integer not null, status text not null, placed_at timestamptz not null)`);

const { rows } = await pool.query('select count(*)::int as n from orders');

if (rows[0].n === 0) {
    const customers = [
        'Fernwood Café',
        'Juniper & Rye',
        'Little Fern',
        'Hearth & Co',
        'Lantern Bar',
        'Oak Street Deli',
        'Morning Tide',
        'Two Herons',
        'Copper Pot',
        'Saltbox Bakery',
    ];
    const products = [
        'Ethiopia Guji · 5 kg',
        'House Espresso · 10 kg',
        'Colombia Huila · 5 kg',
        'Decaf Swiss Water · 2 kg',
        'Kenya AA · 5 kg',
        'Cold Brew Blend · 10 kg',
    ];
    let seed = 7;
    const random = () => (seed = (seed * 16807) % 2147483647) / 2147483647;
    const values = [];

    for (let i = 0; i < 640; i++) {
        const day = Math.floor(random() * 30);
        const status = random() < 0.09 ? 'refunded' : 'paid';
        values.push(
            `('${customers[Math.floor(random() * customers.length)].replace("'", "''")}', '${products[Math.floor(random() * products.length)]}', ${Math.round(4200 + random() * 21000)}, '${status}', now() - interval '${day} days ${Math.floor(random() * 20)} hours')`,
        );
    }

    await pool.query(
        `insert into orders (customer, product, total_cents, status, placed_at) values ${values.join(',')}`,
    );
    console.log('Seeded 640 orders');
}

await pool.end();

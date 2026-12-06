import pg from 'pg';

export const pool = new pg.Pool({
    connectionString: 'postgres://postgres:shop@127.0.0.1:5432/shop',
});

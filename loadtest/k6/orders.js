// Requirement 5: places orders through nginx, so the three workers share the confirmation emails.
// Afterwards, order_confirmations shows which worker sent each email (SCALING.md, step 4).
//
//   k6 run loadtest/k6/orders.js
//
// Needs the admin account from `php artisan perf:seed` (admin@test.com).

import http from 'k6/http';
import { check } from 'k6';

const BASE = __ENV.BASE_URL || 'http://localhost:8000';
const API = `${BASE}/api/v1`;
const ORDERS = Number(__ENV.ORDERS || 30);
const JSON_HEADERS = { 'Content-Type': 'application/json', Accept: 'application/json' };

export const options = {
  scenarios: {
    orders: { executor: 'shared-iterations', vus: 5, iterations: ORDERS, maxDuration: '3m' },
  },
  thresholds: { checks: ['rate==1'] },
};

// Two products with enough stock: every order has two lines, like a real basket.
export function setup() {
  const login = http.post(`${API}/auth/login`, JSON.stringify({ email: 'admin@test.com', password: 'Admin1234' }), {
    headers: JSON_HEADERS,
  });
  if (login.status !== 200) {
    throw new Error(`Admin login failed (HTTP ${login.status}). Run: docker compose exec app php artisan perf:seed`);
  }
  const admin = { ...JSON_HEADERS, Authorization: `Bearer ${login.json().access_token}` };

  const productIds = [];
  for (const name of ['Scaling test pen', 'Scaling test notebook']) {
    const res = http.post(
      `${API}/products`,
      JSON.stringify({ name, category: 'books', price: 5, stock: ORDERS * 10 }),
      { headers: admin },
    );
    if (res.status !== 201) {
      throw new Error(`Product creation failed (HTTP ${res.status}): ${res.body}`);
    }
    productIds.push(res.json().data.id);
  }

  return { productIds, run: Date.now() };
}

export default function (data) {
  // A new customer for each order.
  const email = `scale-${data.run}-${__VU}-${__ITER}@example.test`;
  const register = http.post(
    `${API}/auth/register`,
    JSON.stringify({ name: 'Scale test', email, password: 'Secret123', password_confirmation: 'Secret123' }),
    { headers: JSON_HEADERS },
  );
  if (!check(register, { 'customer registered': (r) => r.status === 201 })) {
    return;
  }

  const order = http.post(
    `${API}/orders`,
    JSON.stringify({ items: data.productIds.map((id) => ({ product_id: id, quantity: 1 })) }),
    { headers: { ...JSON_HEADERS, Authorization: `Bearer ${register.json().access_token}` } },
  );
  check(order, { 'order placed': (r) => r.status === 201 });
}

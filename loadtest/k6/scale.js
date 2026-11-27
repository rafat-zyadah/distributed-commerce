// Requirement 5: 500 requests through nginx, counted by the instance that answered (X-Served-By).
// See SCALING.md for the two runs (all instances up, then one instance stopped during the run).
//
//   k6 run -e LABEL=scale loadtest/k6/scale.js
//
// Writes loadtest/results/<LABEL>.json and prints how many requests each instance served.

import http from 'k6/http';
import { check, sleep } from 'k6';
import { Counter } from 'k6/metrics';

const BASE = __ENV.BASE_URL || 'http://localhost:8000';
const LABEL = __ENV.LABEL || 'scale';
const REQUESTS = Number(__ENV.REQUESTS || 500);
const VUS = Number(__ENV.VUS || 10);
// Each virtual user waits this long between requests: 10 users x 2 per second = about
// 20 requests per second, so 500 requests take about 25 seconds. Long enough to stop an instance.
const PAUSE_SECONDS = Number(__ENV.PAUSE || 0.5);
const INSTANCES = (__ENV.INSTANCES || 'app-1,app-2,app-3').split(',');

const metricName = (instance) => `served_${instance.replace(/[^a-zA-Z0-9]/g, '_')}`;

const servedBy = {};
for (const instance of INSTANCES) {
  servedBy[instance] = new Counter(metricName(instance));
}
const servedByOther = new Counter('served_other');
const failedRequests = new Counter('failed_requests');
const retriedByNginx = new Counter('retried_by_nginx');

export const options = {
  scenarios: {
    spread: {
      executor: 'shared-iterations', // exactly REQUESTS requests in total
      vus: VUS,
      iterations: REQUESTS,
      maxDuration: '5m',
    },
  },
  thresholds: {
    failed_requests: ['count<1'],
  },
};

export function setup() {
  const res = http.get(`${BASE}/api/v1/products?per_page=10`, { headers: { Accept: 'application/json' } });
  if (!header(res, 'X-Served-By')) {
    throw new Error('No X-Served-By header: rebuild and start the stack (docker compose up -d --build).');
  }
}

export default function () {
  const page = 1 + Math.floor(Math.random() * 20);
  const res = http.get(`${BASE}/api/v1/products?per_page=10&page=${page}`, {
    headers: { Accept: 'application/json' },
    tags: { name: 'products' },
  });

  if (!check(res, { 'status 200': (r) => r.status === 200 })) {
    failedRequests.add(1);
  }

  const instance = header(res, 'X-Served-By');
  (servedBy[instance] || servedByOther).add(1);

  // nginx lists every instance it tried. Two addresses: the first one failed, the request was retried.
  if ((header(res, 'X-Upstream') || '').includes(',')) {
    retriedByNginx.add(1);
  }

  sleep(PAUSE_SECONDS);
}

function header(res, name) {
  const wanted = name.toLowerCase();
  const key = Object.keys(res.headers).find((k) => k.toLowerCase() === wanted);
  return key ? res.headers[key] : null;
}

function count(data, metric) {
  const m = data.metrics[metric];
  return m && m.values && m.values.count !== undefined ? m.values.count : 0;
}

export function handleSummary(data) {
  const total = count(data, 'iterations');
  const rows = INSTANCES.map((instance) => [instance, count(data, metricName(instance))]);
  rows.push(['other', count(data, 'served_other')]);

  const lines = [
    `\nLabel: ${LABEL}`,
    `requests: ${total}   failed: ${count(data, 'failed_requests')}   retried by nginx: ${count(data, 'retried_by_nginx')}`,
    `${'instance'.padEnd(10)}${'requests'.padStart(10)}${'share'.padStart(10)}`,
  ];
  for (const [instance, served] of rows) {
    const share = total ? `${((served / total) * 100).toFixed(1)}%` : 'n/a';
    lines.push(`${instance.padEnd(10)}${String(served).padStart(10)}${share.padStart(10)}`);
  }

  const report = {
    label: LABEL,
    base_url: BASE,
    requests: total,
    failed: count(data, 'failed_requests'),
    retried_by_nginx: count(data, 'retried_by_nginx'),
    served_by: Object.fromEntries(rows),
    metrics: data.metrics,
  };

  return {
    [`loadtest/results/${LABEL}.json`]: JSON.stringify(report, null, 2),
    stdout: lines.join('\n') + '\n',
  };
}

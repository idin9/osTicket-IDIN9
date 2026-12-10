# Monitoring osTicket with Grafana

This guide connects Grafana to the osTicket monitoring API added in v1.18.5.2:

| Endpoint | Format | Use for |
|---|---|---|
| `GET /api/metrics` | Prometheus text | Prometheus / Grafana Agent / VictoriaMetrics scraping, alerting, long-term trends |
| `GET /api/metrics.json` | JSON snapshot | Grafana **Infinity** data source: stat panels, ticket tables, daily series with auto refresh |

Full endpoint reference: [`api/README.md`](../../api/README.md#8-monitoring-metrics-prometheus).

---

## 1. Create an API key

1. `Admin Panel → Manage → API Keys → Add New API Key`
2. Enable **Can Read Tickets** (the monitoring endpoints are read-only; no mapped staff member is required)
3. Set the IP restriction to the address Grafana/Prometheus scrapes from, or `0.0.0.0/0` for any source
4. Save and copy the generated key

All examples below use `$OSTICKET_API_KEY`.

Authenticate with any of:

```
X-API-Key: $OSTICKET_API_KEY                    (osTicket default)
Authorization: Bearer $OSTICKET_API_KEY          (Prometheus bearer_token)
Authorization: Basic base64($OSTICKET_API_KEY:)  (HTTP basic, username = key)
```

Quick check:

```bash
curl -sS -H "X-API-Key: $OSTICKET_API_KEY" https://help.example.com/api/metrics | head
curl -sS -H "X-API-Key: $OSTICKET_API_KEY" "https://help.example.com/api/metrics.json?list=in_progress" | head
```

---

## 2. Option A — Prometheus (recommended for metrics & alerting)

Prometheus computes rates and keeps history; Grafana just queries it. osTicket is only hit at the scrape interval.

### Prometheus `prometheus.yml`

```yaml
scrape_configs:
  - job_name: osticket
    scrape_interval: 30s
    metrics_path: /api/metrics
    scheme: https
    static_configs:
      - targets: ['help.example.com']
    # osTicket accepts HTTP basic auth where the username is the API key
    basic_auth:
      username: '$OSTICKET_API_KEY'
      password: 'x'
```

Or with a bearer token (Prometheus ≥ 2.40):

```yaml
    authorization:
      type: Bearer
      credentials: '$OSTICKET_API_KEY'
```

Restart Prometheus, then verify at `http://prometheus:9090/targets` and in the graph UI with e.g. `osticket_tickets_overdue`.

### Grafana data source

1. **Connections → Data sources → Add data source → Prometheus**
2. URL: `http://prometheus:9090`
3. Auth: mirror the same basic-auth/bearer settings if Prometheus itself requires it
4. Save & test

Useful queries:

| Panel | Query |
|---|---|
| Opened per day (rate) | `increase(osticket_tickets_created_total[$__interval])` |
| Opened last 7 days | `sum(osticket_tickets_opened{window="7d"})` |
| Due in 7 days | `osticket_tickets_due_in_7_days` |
| Overdue | `osticket_tickets_overdue` |
| In progress | `osticket_tickets_in_progress` |
| Status breakdown | `sum by (state) (osticket_tickets)` |
| Unassigned | `osticket_tickets_unassigned` |

### Example alert rules

```yaml
groups:
  - name: osticket
    rules:
      - alert: OsTicketOverdueTickets
        expr: osticket_tickets_overdue > 5
        for: 15m
        labels: {severity: warning}
        annotations:
          summary: "{{ $value }} overdue tickets in osTicket"

      - alert: OsTicketTicketSpike
        expr: increase(osticket_tickets_created_total[1h]) > 50
        labels: {severity: info}
        annotations:
          summary: "{{ $value }} tickets created in the last hour"
```

---

## 3. Option B — Infinity data source (JSON snapshot, no Prometheus needed)

The [Infinity data source](https://grafana.com/docs/plugins/yesoreyeram-infinity-datasource/latest/) queries `GET /api/metrics.json` directly. Every panel refresh triggers one HTTP request to osTicket, so keep the dashboard refresh at **30s–1m** (the queries are cheap SQL aggregates, but be polite).

### Data source setup

1. Install the plugin: `grafana-cli plugins install yesoreyeram-infinity-datasource` (bundled with Grafana Cloud / most recent Grafana versions)
2. **Connections → Data sources → Add data source → Infinity**
3. **Authentication**: `API Key`
   - Key name: `X-API-Key`
   - Key type: `Header`
   - Key value: `$OSTICKET_API_KEY` (stored securely by Grafana)
   - Alternatively `Basic Auth` with *User* = API key and any password, or `Bearer Token` = API key
4. **Allowed hosts**: add `https://help.example.com` (required by Infinity's URL allow-list; without it queries are rejected)
5. Save & test

### Query recipes

All queries are type **JSON**, source **URL**, parser **Simple**.

**Stat panels (single numbers)** — URL `${base_url}/api/metrics.json?list=none&days=1`:

| Setting | Value |
|---|---|
| Root selector | `metrics` |
| JSON options → Root is not array | ✅ enabled |
| Format | `Table` |
| Columns | selector `tickets_opened_7d` → number (or `tickets_overdue`, `tickets_due_in_7_days`, `tickets_in_progress`, `tickets_unassigned`, `tickets_opened_today`) |

**Tickets opened per day (time series)** — URL `${base_url}/api/metrics.json?days=30&list=none`:

| Setting | Value |
|---|---|
| Root selector | `opened_per_day` |
| Format | `Time series` |
| Columns | `date` → timestamp (format `YYYY-MM-DD`), `count` → number |

**Tickets by status (pie / bar)** — URL `${base_url}/api/metrics.json?list=none&days=1`:

| Setting | Value |
|---|---|
| Root selector | `metrics` |
| JSON options → Root is not array | ✅ |
| Format | `Table` |
| Columns | `tickets_open`, `tickets_pending`, `tickets_resolved`, `tickets_closed` → number |

Add the **Series to rows** transformation, then use a Pie chart / Bar gauge panel.

**In-progress ticket table** — URL `${base_url}/api/metrics.json?list=in_progress&limit=200`:

| Setting | Value |
|---|---|
| Root selector | `tickets` |
| Format | `Table` |
| Columns | `number`, `subject`, `status`, `priority`, `assignee`, `department` → string; `due_date`, `created` → timestamp (`YYYY-MM-DD HH:mm:ss`); `overdue` → boolean; `url` → string |

Nice extras for the table panel:

- **Data link** on the `URL` column: field override → *Add link* → URL `${__value.raw}` → "Open in osTicket"
- **Cell background** on `Overdue`: field override → *Add boolean mapping / value mapping* → `true` → red "Yes", `false` → "No"
- Sort: click the `Due` column header (the API already returns overdue tickets first, then nearest due date)

### Auto refresh

Set the dashboard refresh interval in the top-right corner (`5s`/`10s`/`30s`/`1m`). With Infinity, each refresh re-queries osTicket; with Prometheus, each refresh only queries Prometheus (osTicket is hit on the scrape interval instead).

---

## 4. Import the sample dashboard

A ready-made dashboard is included at [`docs/monitoring/grafana-dashboard-sample.json`](grafana-dashboard-sample.json):

**Dashboards → New → Import → Upload JSON file**

It contains:

- 6 stat panels: opened today, opened (7d), due in 7 days, overdue, in progress, unassigned
- Time series: tickets opened per day (30 days)
- Pie chart: tickets by status
- Table: tickets currently in progress (subject, priority, assignee, due date, overdue, link)

Two variables need to be configured after import (gear icon → *Variables*):

| Variable | What to set |
|---|---|
| `base_url` | Your osTicket URL, e.g. `https://help.example.com` (no trailing slash) |
| `infinity` | Your Infinity data source |

> The dashboard is Infinity-based so it works without Prometheus. If you set up Option A, you can swap individual panels to the Prometheus queries from section 2 — that gives you true time-range selection for the "opened per day" panel (the JSON endpoint always returns the last `days` days regardless of the dashboard time picker).

---

## 5. Metric reference

| Prometheus metric | JSON `metrics.*` key | Meaning |
|---|---|---|
| `osticket_tickets_created_total` | `tickets_opened_total` | Tickets ever created (counter) |
| `osticket_tickets_opened{window="today\|24h\|7d"}` | `tickets_opened_today/_24h/_7d` | Created within rolling window |
| `osticket_tickets{state="open\|pending\|resolved\|closed"}` | `tickets_by_state` | Count per status state |
| `osticket_tickets_active` | `tickets_active` | Not resolved and not closed |
| `osticket_tickets_in_progress` | `tickets_in_progress` | Status state `open` (the work queue) |
| `osticket_tickets_due_in_7_days` | `tickets_due_in_7_days` | Active + due in the next 7 days |
| `osticket_tickets_overdue` | `tickets_overdue` | Active + due date passed |
| `osticket_tickets_overdue_flagged` | `tickets_overdue_flagged` | Active + flagged `isoverdue` by osTicket's cron |
| `osticket_tickets_unassigned` | `tickets_unassigned` | Active + no agent and no team |
| `osticket_tickets_without_due_date` | `tickets_without_due_date` | Active + no due date |
| — | `tickets` | In-progress ticket list (JSON only) |
| — | `opened_per_day[]` | Zero-filled daily counts (JSON only) |

Notes:

- "Active" = status state is neither `resolved` nor `closed`.
- Due date = `COALESCE(duedate, est_duedate)` — the same effective due date osTicket uses.
- "In progress" = status state `open`. osTicket ships no dedicated "In Progress" status; if you created one, assign it the `open` state (`Admin Panel → Manage → Statuses`) and it will be counted here.
- `osticket_scrape_timestamp_seconds` tells you how fresh the data is.

---

## 6. Troubleshooting

| Symptom | Fix |
|---|---|
| `401 Unauthorized` | Key missing/invalid, wrong header, or **Can Read Tickets** not enabled |
| `401` only from Prometheus/curl `-u` | You are sending the key as the *password* — osTicket reads the **username** (`curl -u "$OSTICKET_API_KEY":`) |
| Infinity: "URL not allowed" | Add the osTicket host to the data source's **Allowed hosts** |
| Infinity: empty table | Check the *Root selector* and that *Root is not array* is enabled for `metrics` queries; test the URL in **Explore** first |
| Stale data | Check `osticket_scrape_timestamp_seconds` / `generated_at`; the metrics are computed live on every request |
| 403 / IP errors | The key's IP restriction does not include the Grafana/Prometheus host — use `0.0.0.0/0` or the correct CIDR |
